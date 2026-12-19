<?php

declare(strict_types=1);

use function Hyperf\Support\env;

return [
    'accessKeyId' => env('SLS_ACCESS_KEY_ID', ''),
    'accessKeySecret' => env('SLS_ACCESS_KEY_SECRET', ''),
    'securityToken' => env('SLS_SECURITY_TOKEN', ''),
    'endpoint' => env('SLS_ENDPOINT', ''), // 例如 https://cn-shanghai.log.aliyuncs.com
    'project' => env('SLS_PROJECT', ''),
    'logStoreName' => env('SLS_LOG_STORE_NAME', ''),
    'topic' => env('SLS_TOPIC', 'api_log'),
    'source' => env('SLS_SOURCE', env('APP_NAME', 'hyperf')),
    'shardKey' => env('SLS_SHARD_KEY', ''),
    'batchSize' => (int) env('SLS_BATCH_SIZE', 100),
    'flushInterval' => (float) env('SLS_FLUSH_INTERVAL', 1),
    'maxConcurrentBatches' => (int) env('SLS_MAX_CONCURRENT_BATCHES', 2),
    'maxPendingBatches' => (int) env('SLS_MAX_PENDING_BATCHES', 4),
    'maxFieldLength' => (int) env('SLS_MAX_FIELD_LENGTH', 262144),
    'maxBatchBytes' => (int) env('SLS_MAX_BATCH_BYTES', 2097152),
    'maxGuzzleConnections' => (int) env('SLS_MAX_GUZZLE_CONNECTIONS', 50),
    'connectTimeout' => (float) env('SLS_CONNECT_TIMEOUT', 3),
    'timeout' => (float) env('SLS_TIMEOUT', 5),
    'maxAttempts' => (int) env('SLS_MAX_ATTEMPTS', 3),
    'retryDelay' => (float) env('SLS_RETRY_DELAY', 0.1),
    'fallbackPath' => env('SLS_FALLBACK_PATH', BASE_PATH . '/runtime/logs/hyperf.log'),
];
