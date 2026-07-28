<?php

declare(strict_types=1);

namespace Ece2\HyperfExtSls;

use BackedEnum;
use Hyperf\Coroutine\Coroutine;
use InvalidArgumentException;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Stringable;
use Throwable;
use UnitEnum;

class SlsHandler extends AbstractProcessingHandler
{
    private const REQUIRED_CONFIG = [
        'accessKeyId',
        'accessKeySecret',
        'endpoint',
        'project',
        'logStoreName',
    ];

    private PooledSlsClient $client;

    private Logger $downgradeLogger;

    /** @var \Aliyun_Log_Models_LogItem[] */
    private array $buffer = [];

    private int $bufferBytes = 0;

    private bool $flushScheduled = false;

    private int $batchSize;

    private float $flushInterval;

    private int $maxFieldLength;

    private int $maxBatchBytes;

    private int $maxAttempts;

    private float $retryDelay;

    /**
     * 创建适配 Monolog 3 的 SLS Handler，并初始化实例级连接池客户端。
     *
     * @param array<string, mixed> $config
     */
    public function __construct(
        private array $config,
        int|string|Level $level = Level::Debug,
        bool $bubble = true
    ) {
        parent::__construct($level, $bubble);

        foreach (self::REQUIRED_CONFIG as $key) {
            if (! isset($config[$key]) || trim((string) $config[$key]) === '') {
                throw new InvalidArgumentException(sprintf('SLS config [%s] cannot be empty.', $key));
            }
        }

        $this->batchSize = max(1, min(4096, (int) ($config['batchSize'] ?? 100)));
        $this->flushInterval = max(0.01, (float) ($config['flushInterval'] ?? 1.0));
        $this->maxFieldLength = max(1024, min(1024 * 1024, (int) ($config['maxFieldLength'] ?? 262144)));
        $this->maxBatchBytes = max(
            1024,
            min(2621440, (int) ($config['maxBatchBytes'] ?? 2097152))
        );
        $this->maxAttempts = max(1, min(10, (int) ($config['maxAttempts'] ?? 3)));
        $this->retryDelay = max(0.01, min(60.0, (float) ($config['retryDelay'] ?? 0.1)));

        $endpoint = trim((string) $config['endpoint']);
        if (! str_contains($endpoint, '://')) {
            $endpoint = 'https://' . $endpoint;
        }

        $this->client = new PooledSlsClient(
            $endpoint,
            (string) $config['accessKeyId'],
            (string) $config['accessKeySecret'],
            (string) ($config['securityToken'] ?? ''),
            max(1, (int) ($config['maxGuzzleConnections'] ?? 50)),
            max(0.1, (float) ($config['connectTimeout'] ?? 3.0)),
            max(0.1, (float) ($config['timeout'] ?? 5.0))
        );

        $fallbackPath = trim((string) ($config['fallbackPath'] ?? ''));
        $handler = new StreamHandler(
            $fallbackPath !== '' ? $fallbackPath : BASE_PATH . '/runtime/logs/hyperf.log',
            Level::Error
        );
        $handler->setFormatter(new LineFormatter(null, 'Y-m-d H:i:s', true, true));
        $this->downgradeLogger = new Logger('sls_fallback', [$handler]);
    }

    /**
     * 将 Monolog 记录标准化后加入批次；非协程环境立即发送，避免记录滞留。
     */
    protected function write(LogRecord $record): void
    {
        try {
            $contents = [
                'message' => $this->normalizeValue($record->message),
                'channel' => $this->normalizeValue($record->channel),
                'level_name' => $record->level->getName(),
                'level' => (string) $record->level->value,
                'datetime' => $record->datetime->format('Y-m-d\TH:i:s.uP'),
            ];

            // 保留 context 与 processor 写入的 extra；冲突字段增加来源前缀，避免覆盖核心日志字段。
            foreach ([
                'context' => $record->context,
                'extra' => $record->extra,
            ] as $source => $fields) {
                foreach ($fields as $key => $value) {
                    $key = $this->normalizeValue((string) $key);
                    if ($key === '') {
                        continue;
                    }

                    $contents[array_key_exists($key, $contents) ? $source . '.' . $key : $key]
                        = $this->normalizeValue($value);
                }
            }

            $itemBytes = 32;
            foreach ($contents as $key => $value) {
                $itemBytes += strlen($key) + strlen($value) + 8;
            }

            // 在 PB 编码前按保守估算控制批次体积，避免单批超过官方 SDK 的 3 MB 限制。
            if ($this->buffer !== [] && $this->bufferBytes + $itemBytes > $this->maxBatchBytes) {
                $this->flush();
            }

            $this->buffer[] = new \Aliyun_Log_Models_LogItem($record->datetime->getTimestamp(), $contents);
            $this->bufferBytes += $itemBytes;
        } catch (Throwable $throwable) {
            $this->writeFallback([$record->toArray()], $throwable, 'normalize');
            return;
        }

        if (! Coroutine::inCoroutine()) {
            $this->flush();
            return;
        }

        // 首条待发送日志启动一次定时刷新；满批发送期间复用该定时器，避免高峰期堆积 sleep 协程。
        if (! $this->flushScheduled) {
            $this->flushScheduled = true;
            if (Coroutine::create(function (): void {
                Coroutine::sleep($this->flushInterval);
                $this->flushScheduled = false;
                $this->flush();
            }) < 0) {
                $this->flushScheduled = false;
                $this->flush();
            }
        }

        if (count($this->buffer) >= $this->batchSize) {
            $this->flush();
        }
    }

    /**
     * 发送当前批次。网络调用在当前协程执行，由连接池限制并发并形成自然背压。
     */
    public function flush(): void
    {
        if ($this->buffer === []) {
            return;
        }

        $batch = $this->buffer;
        $this->buffer = [];
        $this->bufferBytes = 0;

        $request = new \Aliyun_Log_Models_PutLogsRequest(
            (string) $this->config['project'],
            (string) $this->config['logStoreName'],
            (string) ($this->config['topic'] ?? ''),
            (string) ($this->config['source'] ?? ''),
            $batch,
            ($this->config['shardKey'] ?? '') !== '' ? (string) $this->config['shardKey'] : null
        );
        $lastThrowable = null;

        // 网络或服务端临时错误指数退避重试；配置、签名和请求体错误直接降级，避免无效请求放大。
        for ($attempt = 1; $attempt <= $this->maxAttempts; ++$attempt) {
            try {
                $this->client->putLogs($request);
                return;
            } catch (Throwable $throwable) {
                $lastThrowable = $throwable;
                $errorCode = $throwable instanceof \Aliyun_Log_Exception
                    ? (string) $throwable->getErrorCode()
                    : '';
                if ($attempt >= $this->maxAttempts || in_array($errorCode, [
                    'InvalidAccessKey',
                    'InvalidAccessKeyId',
                    'InvalidLogSize',
                    'LogStoreNotExist',
                    'ParameterInvalid',
                    'PostBodyInvalid',
                    'ProjectNotExist',
                    'SignatureNotMatch',
                    'Unauthorized',
                ], true)) {
                    break;
                }

                $delay = $this->retryDelay * (2 ** ($attempt - 1));
                if (Coroutine::inCoroutine()) {
                    Coroutine::sleep($delay);
                } else {
                    usleep((int) ($delay * 1000000));
                }
            }
        }

        if ($lastThrowable !== null) {
            $this->writeFallback(
                array_map(static fn (\Aliyun_Log_Models_LogItem $item): array => $item->getContents(), $batch),
                $lastThrowable,
                'push'
            );
        }
    }

    /**
     * Worker 重置 Handler 时先发送不足一个批次的日志。
     */
    public function reset(): void
    {
        $this->flush();
        parent::reset();
    }

    /**
     * Handler 关闭前同步刷新剩余日志，降低 Worker 退出时的丢失概率。
     */
    public function close(): void
    {
        $this->flushScheduled = false;
        $this->flush();
        parent::close();
    }

    /**
     * 将任意上下文值转换为 SLS Content 所要求的字符串，并限制单字段体积。
     */
    private function normalizeValue(mixed $value): string
    {
        try {
            $normalized = match (true) {
                $value === null => '',
                is_bool($value) => $value ? 'true' : 'false',
                is_int($value), is_float($value) => (string) $value,
                is_string($value) => json_decode(
                    json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                ),
                $value instanceof Throwable => (string) $value,
                $value instanceof BackedEnum => (string) $value->value,
                $value instanceof UnitEnum => $value->name,
                $value instanceof Stringable => (string) $value,
                is_array($value), is_object($value) => json_encode(
                    $value,
                    JSON_UNESCAPED_UNICODE
                    | JSON_UNESCAPED_SLASHES
                    | JSON_INVALID_UTF8_SUBSTITUTE
                    | JSON_THROW_ON_ERROR
                ),
                is_resource($value) => sprintf('resource(%s)', get_resource_type($value)),
                default => get_debug_type($value),
            };
        } catch (Throwable) {
            $normalized = sprintf('[unserializable %s]', get_debug_type($value));
        }

        if (strlen($normalized) <= $this->maxFieldLength) {
            return $normalized;
        }

        $normalized = substr($normalized, 0, $this->maxFieldLength);
        while ($normalized !== '' && preg_match('//u', $normalized) !== 1) {
            $normalized = substr($normalized, 0, -1);
        }

        return $normalized . '...[truncated]';
    }

    /**
     * SLS 发送或序列化失败时把原始记录写入本地文件，避免再次进入当前 Handler。
     *
     * @param array<int, mixed> $records
     */
    private function writeFallback(array $records, Throwable $throwable, string $stage): void
    {
        try {
            $this->downgradeLogger->error(sprintf(
                'SLS %s failed: %s in %s:%d',
                $stage,
                $throwable->getMessage(),
                $throwable->getFile(),
                $throwable->getLine()
            ), [
                'record_count' => count($records),
                'records' => $records,
            ]);
        } catch (Throwable $fallbackThrowable) {
            error_log(sprintf('SLS fallback log failed: %s', $fallbackThrowable->getMessage()));
        }
    }
}
