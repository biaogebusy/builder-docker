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

# 安装部署步骤

本安装包只用于新空数据库。安装脚本发现已有表时停止。
已安装实例的升级和凭据轮换需要单独处理。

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
不要把 `.env`、`private/` 或数据库目录提交到仓库。

编辑 `.env` 的项目名称、端口和 `FRONTEND_ORIGIN`。
前端来源必须是完整的 HTTP 或 HTTPS 来源，不带路径或结尾斜杠。
数据库服务名保持 `DB_HOST=mariadb`。
部署多个实例时，每个实例使用单独目录和 `PROJECT_NAME`。

## 初始化 CMS

```bash
./install.sh
```

脚本先校验 `init.d/drupal-base.gz`、合成内容和 manifest，再检查目标数据库没有表。
随后导入基准库，执行 Drush 数据库更新和缓存重建，激活 root 并配置公共 PKCE 客户端。
OAuth 签名密钥在每个实例的 `private/oauth/` 下生成，权限为 `0600`，目录不位于 Web 根目录。

基准库只包含必要模块与字段配置、角色、两条合成页面和七个起始组件。
基准库中的 root 被禁用且没有密码哈希。
基准库没有真实用户、会话、令牌、日志、上传文件、短信或 SMTP 凭据。
完整来源和生成规则见 [基准数据库](init.d/BASELINE.md)。

CMS 登录地址为后端的 `/user/login`，用户名为 `root`。
密码从本机 `.env` 的 `SITE_PASSWORD` 读取。
数据库持久化目录为 `maraidb/`。停止容器不删除这个目录。
不要用重装脚本升级已有站点。

## 配置并构建前端

编辑 `web-builder/src/environments/environment.prod.ts`。
将 `apiUrl` 设置为后端地址，将 `oauth.clientId` 设置为本机 `.env` 的 `OAUTH_CLIENT_ID`。
客户端使用授权码与 PKCE，不配置客户端秘密。
回调路径保持 `/me/login/callback`。
CMS 的客户端回调地址由 `FRONTEND_ORIGIN` 加上这个路径生成。

```bash
docker compose up -d --build node
```

使用旧版独立 Compose 的机器执行 `docker-compose up -d --build node`。
将前后端域名分别代理到 `.env` 中的前后端端口，再核对登录、页面和编辑器。

## 安全导出新的基准数据库

继续使用 Drush 导出，但导出源必须是隔离环境中的全新站点。
不要把生产站点的 `drush sql:dump` 结果发布为安装包。
`drush sql:sanitize` 不能保证清除自定义节点、OAuth、短信、SMTP、key-value 或上传文件中的秘密。
生产备份应在受限目录单独保存。

修改 `init.d/baseline.json` 的公开合成内容，或修改 `scripts/baseline.php` 的必要字段和模块配置。
然后执行：

```bash
./scripts/export-baseline.sh ../builder-cms
./scripts/check-security.sh
./scripts/test-install.sh ../builder-cms
```

导出需要 Python 3、tar 和已安装 Composer 依赖的 CMS 代码。
脚本仅复制明确列出的代码和依赖，不复制源站 settings、上传文件或环境变量。
脚本建立内部 Docker 网络和临时空数据库，用 Drupal API 创建合成内容，再执行 `drush sql:dump`。
非允许表只导出结构。
检查器拒绝真实用户、密码哈希、运行数据、客户端秘密、非合成内容与异常 SQL。
源代码或生成输入在构建期间变化时，脚本拒绝发布。

只有检查成功才替换转储和 `baseline-manifest.json`。
manifest 记录文件 SHA256、源码提交、依赖与生成输入摘要、PHP／Drush 版本和镜像摘要。
每次重新导出都必须复核差异并运行真实安装测试，再提交转储与 manifest。
失败候选保留在权限为 `0700` 的临时目录，清理容器和网络后由维护者处理。
仓库 CI 对每次 push 和 PR 执行安装包安全检查。
