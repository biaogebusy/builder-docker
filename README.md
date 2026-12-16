<p align="center">
<img src="./assets/images/logo-white.png" alt="logo" width="100px"/>
</p>
<h1 align="center">信使 Web builder<br>AI 驱动 UI 生成和发布的低代码平台</h1>

<p align="center">
  <br>
  <i>AI 驱动 UI 生成和发布的低代码平台，基于TailwindCss，通过拖拽可视化快速构建现代化响应式UI、动态自定义组件、多主题、多语言的网站应用。AI-powered UI generation and publishing low code platform, built on TailwindCSS, enabling rapid drag-and-drop visual creation of modern responsive UIs, dynamic customizable components, multi-theme, and multi-language web applications.
    </i>
  <br>
</p>

<p align="center">
  <a href="https://builder.design"><strong>https://builder.design</strong></a>
  <br>
</p>

<p align="center">
  <a href="https://github.com/biaogebusy/builder-cms">Builder CMS</a>
  ·
  <a href="https://github.com/biaogebusy/xinshi-mini">信使小程序</a>
  ·
  <a href="https://docs.builder.design"> 文档 </a>
  ·
  <a href="https://www.zhihu.com/people/biaogebusy"> 知乎 </a>
   ·
  <a href="https://github.com/biaogebusy/builder-docker"> Docker 部署</a>
  <br>
  <br>
  <a href="https://space.bilibili.com/457248997/lists/2430152?type=season">观看演示视频</a>
</p>

<p align="center">
  <img style="border-radius:10px" src="./assets/images/builder-entry.png" alt="logo" width="100%"/>
  <br>
  <br>
</p>

> 奥陌陌是已知的第一颗经过太阳系的星际天体，意为"远方信使"。

# 体验与安装

仓库不附带 `drupal-base.gz` 或任何数据库转储。
需要体验的用户请联系信使团队。团队审核需求后，手动生成并通过受控方式提供体验数据库、内容快照和 manifest。
未取得交付文件时，安装脚本立即停止。

## 准备代码与环境

准备 Docker、Docker Compose、Bash、OpenSSL 和 gzip。
CMS 需要按 `composer.lock` 安装依赖，确保 `vendor/bin/drush` 存在。

```bash
git clone https://github.com/biaogebusy/builder-docker
cd builder-docker
git clone --branch 11.x git@github.com:biaogebusy/builder-cms.git builder-cms
git clone --branch master git@github.com:biaogebusy/xinshi-angular.git web-builder
./scripts/prepare-env.sh
```

脚本从 `.env.example` 创建本机 `.env`，生成独立的数据库密码、root 站点密码、hash salt 和公共 OAuth Client ID。
`.env` 的权限为 `0600`，Git 忽略这个文件。安装输出只显示公共 Client ID。
编辑 `.env` 的项目名称、端口和 `FRONTEND_ORIGIN`。
前端来源必须是完整的 HTTP 或 HTTPS 来源，不带路径或结尾斜杠。
数据库服务名保持 `DB_HOST=mariadb`。多个实例使用单独目录和 `PROJECT_NAME`。

## 使用团队交付的数据库

将 `drupal-base.gz`、`baseline-seed.json` 和 `baseline-manifest.json` 放入 `private/baseline/`。
交付目录使用 `0700`，三份文件使用 `0600`。Git 忽略目录和转储文件。
也可以直接指定其他受限交付目录：

```bash
./install.sh
# 或指定团队交付目录
./install.sh /secure/xinshi-baseline
```

脚本先复制交付文件到私有临时目录，校验转储、公开内容快照和 manifest，再确认目标数据库没有表。
脚本随后导入基准库，执行 Drush 更新和缓存重建，激活 root 并配置公共 PKCE 客户端。
新实例生成自己的密码、Client ID 和签名密钥，不使用交付文件中的固定秘密。

签名密钥存放于 Web 根目录外的 `private/oauth/`，权限为 `0600`。
CMS 登录地址为后端 `/user/login`，用户名为 `root`。密码从本机 `.env` 的 `SITE_PASSWORD` 读取。
数据库持久化目录为 `maraidb/`。已有数据库会使安装停止。
已安装实例的升级和凭据轮换单独处理，不使用重装脚本替换业务数据。

## 配置并构建前端

编辑 `web-builder/src/environments/environment.prod.ts`。
将 `apiUrl` 设置为前台来源，将 `port` 设置为 `4200`，将 `oauth.clientId` 设置为本机 `.env` 的 `OAUTH_CLIENT_ID`。
客户端使用授权码与 PKCE，不配置客户端秘密。回调路径保持 `/me/login/callback`。
前台的 CMS API 与登录请求通过同源代理转到后端；`apiUrl` 与生成的前台回调来源必须一致。
CMS 的回调地址由 `FRONTEND_ORIGIN` 加上这个路径生成。

```bash
set -a
source .env
set +a
docker compose -p "$PROJECT_NAME" up -d --build node
```

使用旧版独立 Compose 的机器执行 `docker-compose -p "$PROJECT_NAME" up -d --build node`。
将前后端域名分别代理到 `.env` 中的前后端端口，再核对登录、页面和编辑器。

## 团队从远程基准站点导出

在独立导出机执行。导出机需要 Docker／Compose、Bash、Git、OpenSSH、OpenSSL、Python 3、tar 和 gzip。
源站 SSH 主机指纹和身份必须已验证，远程运维账号必须有 Docker 管理权限。

```bash
./scripts/export-remote-baseline.sh "$SSH_TARGET" "$SOURCE_CONTAINER" "$SOURCE_URI"
./scripts/check-security.sh private/baseline
BASELINE_CODE_DIR=$(cat private/baseline-source/latest-code-path.txt)
./scripts/test-install.sh "$BASELINE_CODE_DIR" private/baseline
```

`SSH_TARGET` 是源站 SSH 目标，`SOURCE_CONTAINER` 是基准 CMS 容器，`SOURCE_URI` 是准确的 HTTPS 后台来源。
脚本在源站通过 Drush 读取三项公开平台配置、全部组件目录和默认示例页，并取得匹配代码快照。
源码和依赖经 SSH 传到导出机。脚本不读取源站用户、会话、令牌、业务表或私钥，不复制 settings、实际上传或 Git 历史。

脚本在导出机的内部 Docker 网络创建全新站点，再用 `drush sql:dump` 生成干净数据库。
转储、已规范化内容快照和 manifest 仅写入 `private/baseline/`，权限为 `0600`，不提交 Git。
多分类组件保留全部关系。图片使用源站公开 HTTPS 引用，不复制上传目录。
缺少三份交付文件、数据或来源摘要不一致、或目标已有表时，安装停止。

维护者必须人工审核内容，并运行数据校验、负向测试和完整安装测试，随后通过受控渠道交付三份文件。
生产备份另行使用 Drush 保存在受限目录，不作为体验数据库交付。
本地合成种子生成器只用于开发验证；真实基准数据使用远程导出入口。

完整运维流程由 `xinshi-docs/stories/operation/database/baseline-export.mdx` 维护，涵盖参数准备、SSH、导出、审核、交付、安装复验和清理。
仓库 CI 检查当前文件、历史和脚本，不生成或发布数据库。
