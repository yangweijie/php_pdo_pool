# Task Plan — 生成 pdo_pool 的 README.md

## 目标
为 TypePHP 版的 PDO 连接池扩展 `pdo_pool` 生成一份准确的 `README.md`，覆盖：
构建为 PHP 扩展的方法、PHP 层用法、API、配置、测试、设计取舍。

## 阶段

### Phase 1 — 收集事实 [complete]
- [x] 读取 `src/PdoPool.php`、`src/PoolConfig.php`，确认公开 API 与配置字段
- [x] 读取 `composer.json`、`project.yml`，确认构建/测试命令
- [x] 检查是否存在遗留计划文件（无）
- 发现：`build/` 是上次 `--dry` 失败留下的空目录，已清除

### Phase 2 — 记录事实到 findings.md [complete]
- [x] 记录源码 API、配置字段、构建命令、测试命令与结果
- [x] 记录需要注意的准确性风险（见 findings.md）

### Phase 3 — 生成 README.md [complete]
- [x] 写入 `README.md`，内容与当前代码严格一致

### Phase 4 — 校验 [complete]
- [x] 复跑 Pest：12 用例 / 28 断言通过，与 README 记录一致
- [x] 未落地的 `minConnections` 已写入“已知限制”，未粉饰
- [x] 构建了 `project.yml`、`composer build`、`vendor/bin/pest` 等命令与实际一致
- [x] 清除了上次 dry-run 遗留的空 `build/` 目录

## Errors Encountered
| Error | Attempt | Resolution |
|-------|---------|------------|
| 无阻塞性错误 | — | — |

## 待办归属
- `PdoPool::getInfo()` 的 docblock 写的是 `@return array{created:int,idle:int,in_use:int,max:int}`，
  但实际返回 `idle/in_use/max` 三个键，没有 `created`。
  **由用户自行修改（`src/PdoPool.php:171`），我不改动代码。**
  README 已按实际返回的三个键记录，用户改注释后无需同步文档。

## 决策
- README 只描述已实现行为；`minConnections` 目前仅做校验、未做预热，必须在文档中如实标注，不粉饰。
- 不因写 README 而修改代码，避免超出请求范围。

---

# Session 2026-09-01 — prewarm 预热功能（已完成）

## 目标
支持在池构造时预建 minConnections 个连接，用 `prewarm` 构造参数控制开关。

## 阶段

### Phase 1 — 源码改动 [complete]
- [x] PoolConfig 增加 `prewarm` 参数（第 9 位，默认 false）
- [x] PdoPool 构造函数实现预热

### Phase 2 — 编译联调 [complete]
- [x] 用户编译 dll 并替换（第 1 次）
- [x] 发现预热只建 1 个连接的 bug（get() 复用空闲连接所致）
- [x] 纯 PHP 复现确认是逻辑 bug；修复为绕过 get() 直接工厂建连
- [x] 用户再次编译（第 2 次）

### Phase 3 — 测试 [complete]
- [x] test_pool_ext.php 扩至 12 个断言用例（含 prewarm on/off）
- [x] 全部 PASS（ALL TESTS PASSED）

## 遗留
- 版本号未设置（扩展未注册 version，composer.json/project.yml 无 version 字段）
- 改动未 commit；README 的 "minConnections 未预热" 已知限制需同步
