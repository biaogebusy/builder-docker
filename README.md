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
需要体验的用户请联系信使团队。团队审核需求后，手动生成并通过受控方式提供体验数据库和 manifest。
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

将 `drupal-base.gz` 和 `baseline-manifest.json` 放入 `private/baseline/`。
交付目录使用 `0700`，两个文件使用 `0600`。Git 忽略目录和转储文件。
也可以直接指定其他受限交付目录：

```bash
./install.sh
# 或指定团队交付目录
./install.sh /secure/xinshi-baseline
```

脚本先复制交付文件到私有临时目录，校验转储、合成内容和 manifest，再确认目标数据库没有表。
脚本随后导入基准库，执行 Drush 更新和缓存重建，激活 root 并配置公共 PKCE 客户端。
新实例生成自己的密码、Client ID 和签名密钥，不使用交付文件中的固定秘密。

签名密钥存放于 Web 根目录外的 `private/oauth/`，权限为 `0600`。
CMS 登录地址为后端 `/user/login`，用户名为 `root`。密码从本机 `.env` 的 `SITE_PASSWORD` 读取。
数据库持久化目录为 `maraidb/`。已有数据库会使安装停止。
已安装实例的升级和凭据轮换单独处理，不使用重装脚本替换业务数据。

## 配置并构建前端

编辑 `web-builder/src/environments/environment.prod.ts`。
将 `apiUrl` 设置为后端地址，将 `oauth.clientId` 设置为本机 `.env` 的 `OAUTH_CLIENT_ID`。
客户端使用授权码与 PKCE，不配置客户端秘密。回调路径保持 `/me/login/callback`。
CMS 的回调地址由 `FRONTEND_ORIGIN` 加上这个路径生成。

```bash
docker compose up -d --build node
```

使用旧版独立 Compose 的机器执行 `docker-compose up -d --build node`。
将前后端域名分别代理到 `.env` 中的前后端端口，再核对登录、页面和编辑器。

## 团队手动导出与交付

仅在可信维护环境中运行。导出需要 Python 3、tar 和已安装 Composer 依赖的 CMS 代码。
下面的命令使用仓库内的 CMS 目录；维护环境使用相邻源码时，将参数改为 `../builder-cms`。

```bash
./scripts/export-baseline.sh ./builder-cms
./scripts/check-security.sh private/baseline
./scripts/test-install.sh ./builder-cms private/baseline
```

导出脚本只复制明确列出的代码和依赖，不复制源站 settings、环境变量或上传文件。
脚本在内部 Docker 网络中创建全新站点，通过 Drupal API 创建合成配置、两条页面和七个组件，再执行 `drush sql:dump`。
非允许表只导出结构。校验成功才写入 `private/baseline/`，文件不进入 Git。
manifest 记录来源、生成输入、镜像、版本和 SHA256，和转储一起受控交付。

维护者必须复核内容差异，运行安全检查和真实安装测试，再交付这两个文件。
不得提供生产数据库转储。`drush sql:sanitize` 不能保证清除自定义内容、认证与服务秘密。
生产备份保存在受限目录，与体验数据库分开管理。

CI 检查仓库不跟踪数据库转储、交付 manifest、环境变量、数据目录和私钥，并检查脚本语法。
体验数据库的内容校验和完整安装测试在团队生成交付文件后执行。
完整规则见 [数据库交付流程](init.d/BASELINE.md)。
