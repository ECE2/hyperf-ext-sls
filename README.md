# Hyperf SLS 日志扩展

面向 Hyperf 3、PHP 8.1+ 和 Monolog 3 的阿里云日志服务 Handler。组件使用官方日志服务 SDK 的 `PutLogs` 接口，以 PB 格式、AccessKey 签名和压缩方式写入 Logstore，不需要开启 Web Tracking。

## 安装

```shell
composer require ece2/hyperf-ext-sls:^2.0
php bin/hyperf.php vendor:publish ece2/hyperf-ext-sls
```

发布命令只会创建 `config/autoload/sls.php`，不会覆盖应用现有的 `logger.php`。

## 配置日志 Handler

将以下 Handler 合并到 `config/autoload/logger.php` 对应日志组的 `handlers` 中：

```php
use Ece2\HyperfExtSls\SlsHandler;
use Monolog\Level;

return [
    'default' => [
        'handlers' => [
            [
                'class' => SlsHandler::class,
                'constructor' => [
                    'config' => config('sls'),
                    'level' => Level::Info,
                ],
            ],
        ],
    ],
];
```

至少需要配置以下环境变量：

```dotenv
SLS_ACCESS_KEY_ID=
SLS_ACCESS_KEY_SECRET=
SLS_ENDPOINT=https://cn-shanghai.log.aliyuncs.com
SLS_PROJECT=
SLS_LOG_STORE_NAME=
SLS_TOPIC=api_log
SLS_SOURCE=hyperf
```

使用 STS 临时凭据时可额外配置 `SLS_SECURITY_TOKEN`。生产环境应使用仅具有目标 Project、Logstore 写权限的 RAM 身份，不要使用主账号长期 AccessKey。

## 批量与连接池

- 协程环境下，默认累计 100 条、估算达到 2 MiB 或等待 1 秒后提交批次。发送协程负责 PB 编码、压缩、HTTP 请求和重试，业务协程无需等待 SLS 返回。
- 每个 Handler 默认最多同时发送 2 批，且不超过连接池上限。繁忙时按提交顺序缓存最多 4 批，由空闲下来的发送协程继续处理。将 `SLS_MAX_PENDING_BATCHES` 设为 0 可关闭排队。并发上限和排队容量按实例计算，多进程、多日志通道各自独立。
- HTTP 传输使用当前客户端实例自己的 Hyperf `PoolHandler`，不会修改 Tea SDK 的进程级全局配置。
- 队列已满、发送协程创建失败或投递失败时，当前批次写入 `SLS_FALLBACK_PATH`，默认为 `runtime/logs/hyperf.log`。可搜索 `SLS overflow failed`、`SLS dispatch failed` 和 `SLS push failed` 区分原因。队列满时业务协程会承担文件写入开销，落盘后不会自动补投。
- 非协程环境立即同步发送。显式调用 `flush()`、`reset()` 或 `close()` 会提交尾批，在协程内最多等待 `SLS_TIMEOUT` 秒。超时后发送协程仍可继续处理。队列仅保存在内存中，进程被强制终止时未完成的日志可能丢失。

可按业务量调整：

```dotenv
SLS_BATCH_SIZE=100
SLS_FLUSH_INTERVAL=1
SLS_MAX_CONCURRENT_BATCHES=2
SLS_MAX_PENDING_BATCHES=4
SLS_MAX_GUZZLE_CONNECTIONS=50
SLS_CONNECT_TIMEOUT=3
SLS_TIMEOUT=5
SLS_MAX_ATTEMPTS=3
SLS_RETRY_DELAY=0.1
SLS_MAX_FIELD_LENGTH=262144
SLS_MAX_BATCH_BYTES=2097152
```

若需要把同一生产者的数据固定路由到一个 Shard，可配置 `SLS_SHARD_KEY`；未配置时使用 SLS 负载均衡写入模式。并发请求仍可能按不同顺序到达，如业务要求严格顺序，还需在调用侧串行写入。

## 从 1.x 升级

2.x 是破坏性版本：

- 只支持 Hyperf 3、Monolog 3 和 PHP 8.1+。
- 从匿名 `PutWebtracking` 切换为鉴权 `PutLogs`，请关闭 Logstore 的 Web Tracking 开关。
- 不再发布并覆盖 `config/autoload/logger.php`，需手动合并上方 Handler 配置。
- `context` 和 Monolog Processor 写入的 `extra` 都会保存；数组和对象会转为 JSON 字符串。
- 旧版如果曾在 `vendor` 内手动修改 `write()` 方法签名，升级后应删除该补丁并重新安装依赖。
