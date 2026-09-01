# Findings — pdo_pool 项目事实

来源：`src/`、`project.yml`、`composer.json`、上一轮 TypePHP 探索与 Pest 运行结果。

## 源码结构（namespace `PdoPool\`，PSR-4 映射到 `src/`）
- `src/PdoPool.php` — 池核心，`final class PdoPool`
- `src/PoolConfig.php` — 配置值对象
- `src/ConnectionException.php` — 建连失败
- `src/PoolExhaustedException.php` — 池耗尽

## 公开 API（PdoPool）
| 方法 | 说明 |
|---|---|
| `__construct(PoolConfig $config, ?\Closure $factory = null, ?\Closure $closer = null)` | factory 默认 `new \PDO(...)`；factory 签名 `(string $dsn, string $user, string $pass, array $options): object` |
| `get(): object` | 复用健康空闲连接，否则在 max 内新建；耗尽抛 `PoolExhaustedException`，建连失败抛 `ConnectionException` |
| `put(object $conn): void` | 归还；不健康则直接物理关闭 |
| `run(\Closure $fn): mixed` | 借用 + `finally` 归还，回调抛异常也会归还 |
| `close(object $conn): void` | 关闭单个连接 |
| `closeAll(): void` | 关闭全部持有连接 |
| `getInfo(): array` | `['idle' => int, 'in_use' => int, 'max' => int]` |

## PoolConfig 字段
`dsn`(必填)、`username`(默认 '')、`password`(默认 '')、`options`(默认 [])、
`minConnections`(默认 1)、`maxConnections`(默认 10)、`idleTimeoutSeconds`(默认 60)、
`healthCheckQuery`(默认 `'SELECT 1'`，空串表示跳过健康检查)。
构造时校验：`maxConnections >= 1`、`minConnections <= maxConnections`，否则 `InvalidArgumentException`。

## 运行时行为要点
- 复用前用 `healthCheckQuery` 探活（`query()` 返回 false 或抛异常即视为死连接）。
- `idleTimeoutSeconds > 0` 时，在 `get()` 开头淘汰超时空闲连接；`<= 0` 表示不淘汰。
- 连接池上限按 `count(idle) + count(inUse)` 计算，达到即抛 `PoolExhaustedException`。
- PDO 没有显式 close()，物理关闭语义是丢弃引用交给 GC；可通过注入 `closer` 回调做自定义清理。

## 构建（TypePHP → PHP 扩展）
- `project.yml`：`mode: ext`、`name: pdo_pool`、`ext-deps: [pdo, pdo_mysql]`（缺依赖时 Zend 拒绝加载）。
- 编译器入口：`<typephp-compiler>/bin/tpc.php project.yml --mode=ext -o pdo_pool`
- 前置依赖：PHPX（需先构建 `libphpx.dylib` 并设置 `PHPX_HOME`）。
- 本机限制：PHPX 未构建，编译在 `validatePhpxLibrary()` 处中止；这是环境问题，非源码问题。

## 测试
- Pest 3，配置 `phpunit.xml`，`tests/Pest.php` 绑定 `PdoPool\Test\TestCase`。
- 用例 12 个 / 28 个断言，全通过；含真实 PDO(sqlite) 集成用例（无驱动时 skip）。
- 注意：PHP 8.5 下 `pestphp/pest ^3` 的传递依赖 `brianium/paratest` 声明不支持 8.5，
  安装需 `composer install --ignore-platform-reqs`。
- 测试用 `tests/Support/FakePdo.php` 作为无驱动替身，可切换健康状态。

## 准确性风险（README 必须如实反映）
1. `minConnections` 目前**只参与校验，未实现预热/最小保活**——文档必须标注，不能描述为已生效。
2. 连接类型标注为 `object` 而非 `\PDO`，这是为了让测试注入 FakePdo；真实使用传 `\PDO`。
3. 编译产物需自行安装到 PHP 扩展目录，README 要给出临时加载与永久安装两种方式。

## 追加（2026-09-01 prewarm 会话）
- `PoolConfig` 新增第 9 个构造参数 `public bool $prewarm = false`（默认关闭，向后兼容）
- `PdoPool` 构造函数：prewarm=true 时直接调用工厂创建 minConnections 个连接放入空闲池，**不能用 `put($this->get())` 循环**——get() 会复用刚归还的空闲连接，导致永远只有 1 个连接（已用纯 PHP 复现确认是逻辑 bug，非编译问题）
- 扩展当前未注册版本号：`phpversion('pdo_pool')` 返回 false，`php --ri pdo_pool` 报 not present；composer.json/project.yml 均无 version 字段
- 测试坏连接的可靠手法：池外独立 PDO 查 `SELECT CONNECTION_ID()` 后 `KILL <id>`；`KILL CONNECTION_ID()` 会杀掉执行会话自身抛 1317
- 调试技巧：`php -n -d extension_dir=... -d extension=pdo_mysql` 不加载 pdo_pool 扩展、直接 require src/ 可区分"逻辑 bug"与"编译 bug"
