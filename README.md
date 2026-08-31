# pdo_pool

用 [TypePHP](https://github.com/swoole/typephp) 编写的 **PDO 连接池**，源码在 `src/`，通过 `tpc --mode=ext` 编译为标准的 PHP 扩展（`pdo_pool.so` / `pdo_pool.dll`）。

同一份源码也可以不经编译、直接作为普通 PHP 库使用（Composer autoload），因此单元测试可以完全在本地跑通。

## 特性

- 复用已打开的 PDO 连接，只在池空且未达上限时才新建连接。
- 复用前用一条轻量 SQL（默认 `SELECT 1`）探活，自动丢弃失效连接。
- 超过 `idleTimeoutSeconds` 的空闲连接在下一次获取时被淘汰，避免长期占用数据库资源。
- 池耗尽抛 `PoolExhaustedException`（不静默阻塞），建连失败统一包装为 `ConnectionException`。
- `run()` 借用连接并在 `finally` 中归还，回调抛异常也不会泄漏连接。
- 连接的创建与关闭可通过闭包注入，便于测试与自定义清理逻辑。

## 目录结构

```text
php_db_pool/
├── project.yml                        # TypePHP 构建配置（mode: ext）
├── composer.json                      # 普通 PHP 用法与 Pest 依赖
├── phpunit.xml                        # Pest 配置
├── src/
│   ├── PdoPool.php                    # 连接池核心
│   ├── PoolConfig.php                 # 配置值对象
│   ├── ConnectionException.php        # 建连失败
│   └── PoolExhaustedException.php     # 池耗尽
└── tests/
    ├── Pest.php
    ├── TestCase.php
    ├── Support/FakePdo.php            # 无驱动的 PDO 替身
    └── PdoPoolTest.php
```

命名空间为 `PdoPool\`，PSR-4 映射到 `src/`。

## 编译为 PHP 扩展

### 前置条件

- PHP 8.4 / 8.5，且带 PDO 与对应驱动（`pdo_mysql`、`pdo_pgsql` 等）
- TypePHP 编译器（本仓库按 `/Volumes/data/git/php/typephp-compiler` 位置引用，可自行替换）
- **PHPX 已构建**：`libphpx.dylib` / `libphpx.so` 存在，并通过 `PHPX_HOME` 指向其安装目录。未构建 PHPX 时编译会在 `validatePhpxLibrary()` 阶段中止。

### 编译

```bash
# 构建 PHPX（以 TypePHP 源码内的子模块为例）
cmake --build /Volumes/data/git/php/typephp-compiler/vendor/swoole/phpx/build
export PHPX_HOME=/Volumes/data/git/php/typephp-compiler/vendor/swoole/phpx

# 编译为扩展
php /Volumes/data/git/php/typephp-compiler/bin/tpc.php project.yml --mode=ext -o pdo_pool
# 产物：pdo_pool.so（Linux/macOS）或 pdo_pool.dll（Windows）
```

或直接用 Composer 脚本：

```bash
composer build
```

`project.yml` 中声明了 `ext-deps: [pdo, pdo_mysql]`，缺少这些 Zend 扩展时 PHP 会拒绝加载 `pdo_pool.so`。

### 安装

```bash
# 临时加载（测试用）
php -d extension=./pdo_pool.so -r 'var_dump(class_exists("PdoPool\PdoPool"));'

# 永久安装
sudo cp pdo_pool.so "$(php-config --extension-dir)/"
echo "extension=pdo_pool" | sudo tee /etc/php/8.5/mods-available/pdo_pool.ini
sudo phpenmod pdo_pool
```

## 用法

### 作为 PHP 扩展使用

扩展加载后，`PdoPool\` 下的类在任意 PHP 代码中直接可用：

```php
<?php

use PdoPool\PdoPool;
use PdoPool\PoolConfig;
use PdoPool\PoolExhaustedException;

$pool = new PdoPool(new PoolConfig(
    dsn: 'mysql:host=127.0.0.1;dbname=test;charset=utf8mb4',
    username: 'root',
    password: 'secret',
    options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
    maxConnections: 20,
    idleTimeoutSeconds: 60,
));

// 推荐：run() 自动归还连接
$users = $pool->run(function (\PDO $db): array {
    return $db->query('SELECT id, name FROM users LIMIT 10')->fetchAll(\PDO::FETCH_ASSOC);
});

// 手动借用 / 归还
try {
    $db = $pool->get();
    $db->prepare('UPDATE users SET name = ? WHERE id = ?')->execute(['Alice', 1]);
} finally {
    $pool->put($db);
}
```

### 作为普通 PHP 库使用

不编译也能用，靠 Composer autoload 加载同一份 `src/`：

```php
require 'vendor/autoload.php';

$pool = new \PdoPool\PdoPool(new \PdoPool\PoolConfig(dsn: 'sqlite::memory:'));
```

## API

| 方法 | 说明 |
|---|---|
| `__construct(PoolConfig $config, ?\Closure $factory = null, ?\Closure $closer = null)` | `factory` 默认 `new \PDO(...)`，签名为 `(string $dsn, string $user, string $pass, array $options): object`；`closer` 在池物理关闭连接时回调 |
| `get(): object` | 取一个连接：优先复用健康空闲连接，否则新建；池满抛 `PoolExhaustedException` |
| `put(object $conn): void` | 归还连接；不健康的连接会被直接丢弃而非回收 |
| `run(\Closure $fn): mixed` | 借用连接执行回调并返回其结果，无论回调是否抛异常都会归还 |
| `close(object $conn): void` | 关闭并从池中移除单个连接 |
| `closeAll(): void` | 关闭池持有的全部连接（含已借出的） |
| `getInfo(): array` | 返回 `['idle' => int, 'in_use' => int, 'max' => int]` |

## 配置

`PdoPool\PoolConfig`：

| 字段 | 默认值 | 说明 |
|---|---|---|
| `dsn` | 必填 | PDO DSN，如 `mysql:host=...;dbname=...` |
| `username` | `''` | 数据库用户 |
| `password` | `''` | 数据库密码 |
| `options` | `[]` | 透传给 `PDO` 构造函数的属性数组 |
| `minConnections` | `1` | **注意：目前仅参与参数校验，尚未实现预热 / 最小保活**（见“已知限制”） |
| `maxConnections` | `10` | 池中连接总数上限，必须 `>= 1` |
| `idleTimeoutSeconds` | `60` | 空闲连接淘汰时间（秒）；`<= 0` 表示不淘汰 |
| `healthCheckQuery` | `'SELECT 1'` | 探活 SQL；设为空串 `''` 可跳过探活 |

构造时校验 `maxConnections >= 1` 且 `minConnections <= maxConnections`，违反则抛 `InvalidArgumentException`。

## 行为说明

- **容量计算**：已用容量按 `count(idle) + count(inUse)` 计算，达到 `maxConnections` 即抛异常，不做阻塞等待。
- **探活时机**：`get()` 从空闲队列取出后立即探活；`put()` 归还前也会探活，坏连接不会被回收进池。
- **空闲淘汰**：在每次 `get()` 开始时执行，只淘汰空闲连接，不影响已借出的连接。
- **物理关闭**：PDO 没有显式的 `close()`，池通过丢弃最后一个引用让 GC 释放底层连接；需要自定义清理（如统计、日志）时注入 `closer` 回调。

## 测试

```bash
composer install
vendor/bin/pest
```

> 在 PHP 8.5 上，Pest 3 的传递依赖 `brianium/paratest` 声明的版本约束尚未覆盖 8.5，
> 需 `composer install --ignore-platform-reqs` 安装（运行时无问题）。

当前状态：**12 个用例 / 28 个断言全部通过**，包含：空池新建、空闲复用、池耗尽、借还与异常归还、
归还前与复用前剔除死连接、空闲超时淘汰、单连接与全量关闭、配置校验、建连失败包装，
以及一个真实 PDO（sqlite）的端到端集成用例（无驱动时自动跳过）。

单元测试通过 `tests/Support/FakePdo.php` 注入假的 PDO 替身，因此不需要任何数据库驱动即可运行。

## 设计说明

- **为什么不用 `#[Native]` 类**：池需要持有 PDO（Zend 对象）并动态调用其方法，
  而 Native Class 有严格的 ZendVM 边界限制。这里使用普通 TypePHP 类（注册到 ZendVM），
  PDO 作为内置类在编译期解析、通过 Zend runtime 调用——与 TypePHP 内置支持 `DateTime` 的方式一致。
- **连接类型标注为 `object` 而非 `\PDO`**：为了允许测试注入 `FakePdo`。真实使用传入的仍是 `\PDO` 实例。
- **扩展模式下没有 `main()`**：`src/` 中只有类声明，没有顶层可执行语句，符合 TypePHP 扩展模式的要求。

## 已知限制

1. `minConnections` 目前只做校验，**未实现预热与最小保活**；池是纯惰性的，连接随用随建。
2. `get()` 在池满时立即抛 `PoolExhaustedException`，不支持超时排队等待。
3. 本仓库尚未在本机完成一次完整的 TypePHP 编译（缺少已构建的 PHPX），
   源码结构与项目配置已通过编译器前置校验；完整构建需先按上文步骤构建 PHPX。

## 参考

- `workerman/ext` —— 传统 C 扩展的目录结构与生命周期参考（phpize / config.m4 / MINIT / MSHUTDOWN）。
- `typephp-compiler` —— 本扩展使用的 AOT 编译器，扩展模式文档见 `docs/zh-cn/COMPILATION_MODES.md`。

## 授权

GPL-3.0-or-later（TypePHP 为 GPL-3.0）。
