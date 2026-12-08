# CMS 基线转储

- 文件：`drupal-base.gz`，gzip 压缩的 MariaDB SQL 转储。
- 来源：builder-cms base 环境的 `builder_cms_d11` 数据库。
- 导出日期：2026-10-28。
- 导出时的代码：builder-cms 分支 `11.x`，commit `af55bfe1b`。

builder-cms 发布改变 CMS 基线时，重新导出转储，并更新本文件的记录。
导入脚本在导入后执行 `drush updb -y` 和 `drush cr`，保证数据库结构不落后于代码。

## 2026-12-09：公共客户端标记同步

安装基线的 Consumer `5`、UUID `26708c1e-e288-42fa-8b13-232bfa8d9a5b` 与基础前端使用同一客户端 ID。
本次仅将 `confidential` 从 `true` 改为 `false`，同步用户已批准的生产 base 标记修复，PKCE 维持启用。
SQL 只有该字段的一字节变化，其他 SQL 字节相同。gzip 完整性检查通过，文件从 4,834,029 增至 4,834,031 字节。
原导出日期和来源保留，完整证据由 `xinshi-docs` 的 Simple OAuth 客户端修复记录维护。
