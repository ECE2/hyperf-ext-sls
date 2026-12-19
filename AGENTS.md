# ece2/hyperf-ext-sls 协作指南

本目录是独立 Git 仓库。使用中文交流。跨项目协作参阅 [Daily 工作区指南](../../AGENTS.md)。

## 版本与配置

- 先执行 `git status --short --branch`，核对已有改动。仅要求排查或审查时保持只读。修改限于本次任务，临时文件放在项目外。
- 通过 `README.md`、`composer.json` 和调用方锁文件核对版本。当前 2.x 面向 PHP 8.1+、Hyperf 3、Monolog 3，使用阿里云日志服务 SDK 的 PutLogs 接口。
- `src/ConfigProvider.php` 发布 `publish/sls.php`。应用在自身的 `config/autoload/logger.php` 注册 Handler。改动配置时同步核对构造参数、默认值、旧配置兼容性及 README 示例。
- 配置示例用占位值。日志、异常和交付内容中避免泄露 AccessKey、STS Token、签名、真实请求体及个人信息。

## 发送与异常处理

- `src/SlsHandler.php` 接收 Monolog 的 `LogRecord`。改动序列化时检查上下文类型、异常对象、字段长度、单条及批次大小和 traceId。
- 检查协程内的定时刷新、满批发送、非协程同步刷新及 `reset()`、`close()` 的尾批处理。网络请求前分离当前批次，避免并发写入的后续记录被清空。
- `src/PooledSlsClient.php` 使用客户端实例自己的连接池。调整传输时保持 SDK 接口兼容，核对连接释放、超时和并发上限，避免修改进程级全局配置。
- 临时网络错误按上限退避重试。鉴权、签名、参数等确定性错误按现有分类降级。失败兜底须避免再次进入同一 Handler 形成递归。新增方法和关键分支用中文说明异常处理及副作用。

## 验证

- 执行 `git diff --check`、改动文件的 `php -l` 并核对 SDK、Monolog 与调用方签名。默认不新增测试或执行全量检查。
- 优先用脱敏样例和隔离环境验证正常发送、尾批、重试及降级。真实日志投递按授权的目标和范围执行，交付时说明本地验证、实际投递结果和未覆盖项。
