<?php

declare(strict_types=1);

namespace Ece2\HyperfExtSls;

use BackedEnum;
use Hyperf\Coroutine\Coroutine;
use Hyperf\Engine\Channel;
use Hyperf\Logger\Logger;
use InvalidArgumentException;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\LogRecord;
use RuntimeException;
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

    private int $maxConcurrentBatches;

    private int $maxPendingBatches;

    private int $sending = 0;

    /** @var list<list<\Aliyun_Log_Models_LogItem>> */
    private array $pending = [];

    private ?Channel $drained = null;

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
        $maxConnections = max(1, (int) ($config['maxGuzzleConnections'] ?? 50));
        $this->maxConcurrentBatches = max(1, min($maxConnections, (int) ($config['maxConcurrentBatches'] ?? 2)));
        $this->maxPendingBatches = max(0, (int) ($config['maxPendingBatches'] ?? 4));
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
            $maxConnections,
            max(0.1, (float) ($config['connectTimeout'] ?? 3.0)),
            max(0.1, (float) ($config['timeout'] ?? 5.0))
        );

        $fallbackPath = trim((string) ($config['fallbackPath'] ?? ''));
        $handler = new StreamHandler(
            $fallbackPath !== '' ? $fallbackPath : BASE_PATH . '/runtime/logs/hyperf.log',
            Level::Error
        );
        // 整批落盘时保留超过 Monolog 默认 1000 条的记录。独立文件通道使用 Hyperf 的协程兼容 Logger。
        $formatter = new LineFormatter(null, 'Y-m-d H:i:s', true, true);
        $formatter->setMaxNormalizeItemCount(max($formatter->getMaxNormalizeItemCount(), $this->batchSize));
        $handler->setFormatter($formatter);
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

            $item = new \Aliyun_Log_Models_LogItem($record->datetime->getTimestamp(), $contents);
        } catch (Throwable $throwable) {
            $this->writeFallback([$record->toArray()], $throwable, 'normalize');
            return;
        }

        if (! Coroutine::inCoroutine()) {
            $this->send([$item]);
            return;
        }

        // 换批时先接收新记录，避免旧批次降级写文件让出协程后覆盖其他请求的日志。
        if ($this->buffer !== [] && $this->bufferBytes + $itemBytes > $this->maxBatchBytes) {
            $batch = $this->buffer;
            $this->buffer = [$item];
            $this->bufferBytes = $itemBytes;
            $this->dispatch($batch);
        } else {
            $this->buffer[] = $item;
            $this->bufferBytes += $itemBytes;
        }

        if (count($this->buffer) >= $this->batchSize || $this->bufferBytes >= $this->maxBatchBytes) {
            $this->submitBuffer();
            return;
        }

        // 仅未满批时启动计时，后续批次复用同一个定时协程。
        if (! $this->flushScheduled && $this->buffer !== []) {
            $this->flushScheduled = true;
            try {
                if (Coroutine::create(function (): void {
                    Coroutine::sleep($this->flushInterval);
                    $this->flushScheduled = false;
                    $this->submitBuffer();
                }) > 0) {
                    return;
                }
            } catch (Throwable) {
                // 协程数触顶时不能让尾批无限滞留。
            }
            $this->flushScheduled = false;
            $this->submitBuffer();
        }
    }

    /** 显式刷新时等待已提交批次，最多等待一次请求超时，超时后已有发送协程仍继续处理。 */
    public function flush(): void
    {
        $this->submitBuffer();
        if ($this->sending > 0 && Coroutine::inCoroutine()) {
            $this->drained ??= new Channel(1);
            $this->drained->pop(max(0.1, (float) ($this->config['timeout'] ?? 5)));
        }
    }

    /** 在任何可能让出协程的操作前分离整批记录。 */
    private function submitBuffer(): void
    {
        if ($this->buffer === []) {
            return;
        }

        $batch = $this->buffer;
        $this->buffer = [];
        $this->bufferBytes = 0;
        $this->dispatch($batch);
    }

    /**
     * 限制发送协程和排队批数，饱和时直接落盘，避免业务请求等待 SLS。
     *
     * @param list<\Aliyun_Log_Models_LogItem> $batch
     */
    private function dispatch(array $batch): void
    {
        if (! Coroutine::inCoroutine()) {
            $this->send($batch);
            return;
        }

        if ($this->sending >= $this->maxConcurrentBatches) {
            if (count($this->pending) < $this->maxPendingBatches) {
                $this->pending[] = $batch;
            } else {
                $this->fallbackBatch($batch, new RuntimeException('SLS queue full'), 'overflow');
            }
            return;
        }

        ++$this->sending;
        try {
            $id = Coroutine::create(function () use ($batch): void {
                try {
                    // 新协程会立即运行到第一次挂起，先让业务返回，再做 PB 编码、压缩和网络请求。
                    Coroutine::sleep(0.001);
                    do {
                        $this->send($batch);
                        $batch = array_shift($this->pending);
                    } while ($batch !== null);
                } finally {
                    if (--$this->sending === 0 && $this->drained !== null) {
                        $drained = $this->drained;
                        $this->drained = null;
                        $drained->close();
                    }
                }
            });
            if ($id > 0) {
                return;
            }
            $failure = new RuntimeException('SLS sender unavailable');
        } catch (Throwable $throwable) {
            $failure = $throwable;
        }

        --$this->sending;
        $this->fallbackBatch($batch, $failure, 'dispatch');
    }

    /**
     * 每次只发送已分离的批次，重试期间继续占用同一个发送名额。
     *
     * @param list<\Aliyun_Log_Models_LogItem> $batch
     */
    private function send(array $batch): void
    {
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
            $this->fallbackBatch($batch, $lastThrowable, 'push');
        }
    }

    /** 将发送失败或超出队列容量的批次交给独立文件日志，避免再次进入 SLS。 */
    private function fallbackBatch(array $batch, Throwable $throwable, string $stage): void
    {
        $this->writeFallback(
            array_map(static fn (\Aliyun_Log_Models_LogItem $item): array => $item->getContents(), $batch),
            $throwable,
            $stage
        );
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
                is_string($value) && preg_match('//u', $value) === 1 => $value,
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
