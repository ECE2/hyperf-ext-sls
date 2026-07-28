<?php

declare(strict_types=1);

namespace Ece2\HyperfExtSls;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use Hyperf\Coroutine\Coroutine;
use Hyperf\Guzzle\PoolHandler;

use function Hyperf\Support\make;

/**
 * 在官方日志服务 SDK 的实例内接入 Hyperf Guzzle 连接池，避免修改 Tea SDK 全局配置。
 */
class PooledSlsClient extends \Aliyun_Log_Client
{
    private ClientInterface $pooledClient;

    private ClientInterface $standardClient;

    /**
     * 初始化官方 SLS 客户端，并分别准备协程连接池与非协程 HTTP 客户端。
     */
    public function __construct(
        string $endpoint,
        string $accessKeyId,
        string $accessKeySecret,
        string $securityToken,
        int $maxConnections,
        float $connectTimeout,
        float $timeout
    ) {
        parent::__construct($endpoint, $accessKeyId, $accessKeySecret, $securityToken);

        $options = [
            'connect_timeout' => $connectTimeout,
            'timeout' => $timeout,
            'http_errors' => false,
        ];
        $this->standardClient = new Client($options);

        $options['handler'] = HandlerStack::create(make(PoolHandler::class, [
            'option' => [
                'max_connections' => $maxConnections,
                'connect_timeout' => $connectTimeout,
            ],
        ]));
        $this->pooledClient = new Client($options);
    }

    /**
     * 复用官方 SDK 的 PB 编码、压缩和签名，仅替换实例级 HTTP 传输实现。
     *
     * @param array<string, string> $headers
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    protected function getHttpResponse($method, $url, $body, $headers): array
    {
        $response = (Coroutine::inCoroutine() ? $this->pooledClient : $this->standardClient)->request(
            $method,
            $url,
            [
                'body' => $body,
                'headers' => $headers,
            ]
        );

        $responseHeaders = [];
        foreach ($response->getHeaders() as $name => $values) {
            $responseHeaders[strtolower($name)] = implode(', ', $values);
        }

        return [
            $response->getStatusCode(),
            $responseHeaders,
            (string) $response->getBody(),
        ];
    }
}
