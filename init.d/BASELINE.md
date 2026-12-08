# CMS 基线转储

- 文件：`drupal-base.gz`，gzip 压缩的 MariaDB SQL 转储。
- 来源：builder-cms base 环境的 `builder_cms_d11` 数据库。
- 导出日期：2026-10-28。
- 导出时的代码：builder-cms 分支 `11.x`，commit `af55bfe1b`。

builder-cms 发布改变 CMS 基线时，重新导出转储，并更新本文件的记录。
导入脚本在导入后执行 `drush updb -y` 和 `drush cr`，保证数据库结构不落后于代码。

## 2026-12-09：默认页装饰图片修正

本次修正以上述转储为输入，保留原导出日期和来源。
修正仅在 JSON block `125`、revision `125`、`zh-hans` 的当前与修订正文中，为装饰箭头增加空 `alt` 属性。
两条 `body_value` 记录共增加 26 个 SQL 字节，gzip 文件增加 16 字节，其他 SQL 字节的逐字节回退比对通过。
本分支为待批准的交付候选，生产内容尚未修改，完整记录见 `xinshi-docs` 的 REF-108 基础真实读取专题。
