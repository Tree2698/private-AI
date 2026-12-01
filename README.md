# Private AI

一个可自托管的 AI 聊天和文档问答应用。PHP 和 SQLite 管理账号、会话与文件。Python 在本机完成文档处理和向量检索，聊天生成由你配置的 Responses API 提供。

## 功能

- 支持增量输出、后台生成、停止任务、模型和思考程度切换、Markdown、公式、代码块和图片预览。
- 每个账号独立保存会话和文件。文件管理按会话分组，支持搜索、查看、下载和删除，单文件上限为 48 MiB，单账号存储上限为 2 GiB。达到配额时优先清理符合条件且修改时间最早的文件。
- 支持 PDF、Office 文档、图片、文本和常见压缩包。Word 支持预览、生成和结构化编辑。复杂排版请下载后用 Word 核对。可用格式以页面和部署环境为准。
- 支持会话内 RAG。LangChain 分块，ONNX Runtime 执行本地多语言嵌入，SQLite 和 sqlite-vec 检索片段。Agent 可按需调用检索、分页阅读、文档操作和已配置的技能。MCP 提供可选的本地只读入口。

```mermaid
flowchart LR
    A[浏览器] -->|提交任务、读取进度| B[PHP 聊天和文件 API]
    B --> C[(SQLite 会话、任务和文件索引)]
    H[PHP CLI 后台进程] -->|领取任务和保存回复| C
    H -->|工具调用| D[Python 文档和 RAG Worker]
    D --> E[(SQLite 和 sqlite-vec)]
    H -->|消息和选中的文档片段| F[兼容 Responses API]
    G[本地 MCP 客户端] -->|stdio| E
```

## 目录结构

| 路径 | 用途 |
| --- | --- |
| `web/` | 网页、公开静态资源和允许访问的 PHP 入口。Web 服务器只指向这一层。 |
| `private/app/` | PHP 后端、Agent、账号管理、会话和文件处理。 |
| `private/config/` | 配置模板。复制后所得的本地配置由 Git 忽略。 |
| `private/workers/` | Python 文档、RAG 和 MCP 代码。 |
| `private/deploy/` | Nginx 示例和 PHP 启动入口。 |
| `private/storage/` | 运行时创建的 SQLite 数据、文件和账号密钥。 |
| `private/tests/` | 测试和合成样本。在开发副本中运行。 |

## 五分钟启动

需要 PHP 8.1 以上、Composer 2 和一个支持 `/v1/responses` 的 HTTPS 服务。PHP 需启用 `curl`、`openssl`、`pdo_sqlite`、`fileinfo`、`zip`、`simplexml`、`mbstring`、`iconv` 和 `zlib`。Windows 下可以用 `php --ini` 找到 CLI 配置文件，用 `php -m` 检查扩展。如果 `php` 不在 PATH，将下列命令里的 `php` 换成 `php.exe` 的完整路径。

在 PowerShell 中执行以下命令。已有本地配置时请保留原文件。

```powershell
git clone git@github.com:Tree2698/private-AI.git
Set-Location private-AI
composer install --working-dir=private --no-interaction
Copy-Item private/config/app.example.php private/config/app.php
Copy-Item private/config/tools.example.php private/config/tools.php
New-Item -ItemType Directory -Path private/storage -Force
php private/scripts/check.php
php -d upload_max_filesize=48M -d post_max_size=52M -S 127.0.0.1:8080 -t web
```

1. 打开 `http://127.0.0.1:8080/` 并注册账号。账号密码至少 12 个字符。
2. 在账号设置中填写你的 API 基础地址和密钥，例如 `https://provider.example/v1`。应用会发送 `POST /v1/responses`。地址填到 `/v1` 即可。
3. 网页自动向当前账号的 API 线路获取 `/v1/models`，并在模型下拉菜单里显示结果。`private/config/app.php` 中的 `models` 提供本地备用列表，`default_model` 提供默认选项。模板默认 `gpt-6.2-sol`。如供应商不支持模板中的思考档位，按其能力调整 `reasoning_efforts`。
4. 按下节启动后台生成进程，然后新建会话、选择模型并发送消息。将文件附在消息中发送后，可以在当前会话继续引用它，或者从文件管理中下载、删除。

账号凭据在服务端保存。备份账号和历史数据时保管好 SQLite、上传目录及 `private/storage/account-encryption.key`。迁移账号数据库时需要一并迁移配套密钥。PHP 自带服务器用于本地体验，完整的流式聊天和停止操作建议用支持并发请求的 FastCGI 部署。

## 运行后台生成进程

在仓库根目录打开另一个终端，用与网站一致的 PHP 配置和运行身份执行：

```powershell
php private/scripts/generation-worker.php 1
```

要让两个会话同时生成，在第二个终端运行 `php private/scripts/generation-worker.php 2`。每个进程用不同的编号。同一会话一次只运行一个任务，每个账号最多有两个排队或运行中的任务。每个任务在用户点击发送后进入 SQLite 队列，页面可以关闭。再次打开对应会话，可以查看进度、停止任务或读取保存的回复。文件管理可以切换会话，AI 能按需查找当前会话已发送的附件和生成的文件。

正式部署时，把这些命令交给系统服务或 Windows 任务计划程序，并启用失败重启。PHP CLI 与 Web 后端必须使用同一份应用配置和存储目录。后台进程短暂停止时，未领取的任务会继续排队。若生成进程异常退出，接替该编号的进程会标记任务中断，以避免重复执行已经开始的工具操作。

生成任务默认等待首个有效模型事件 180 秒。之后每收到正文、推理进展或工具参数，重新计算 120 秒的等待窗口。中转站心跳不延长等待。生成超时时，已经显示的正文会保存到会话。会话内可以展开「工具调用」查看执行记录。

## 启用 PowerShell 7 文件工具

在服务器安装 PowerShell 7，将 `private/config/tools.php` 的 `workspace_powershell` 设置为 `pwsh` 的绝对路径。Windows 可用 `(Get-Command pwsh).Source` 查询路径。确认 `tools_enabled` 为 `true`，并重启生成任务进程。配置留空时不提供该工具。

在会话里发送一个 512 KB 以内的 UTF-8 CSV 或 JSON，就可以让 AI 统计 CSV 的行列、统计文本的行数和字节数，或将 JSON 格式化为新的下载文件。也支持读取同一会话的工作区草稿和生成文件。网页的「工具调用」会显示 PowerShell 的执行状态。单次执行最多 12 秒，可通过停止生成取消。

后端验证账号、会话和文件，再将文件内容传给固定脚本的标准输入。模型通过文件 ID 或草稿文件名选择输入，只能使用预设操作。启用该功能不提供任意 PowerShell 命令、脚本或主机路径访问。

## 启用 Python 文档工具

```powershell
python -m venv private/.venv-documents
& ./private/.venv-documents/Scripts/python.exe -m pip install -r private/workers/requirements-documents.txt
(Resolve-Path private/.venv-documents/Scripts/python.exe).Path
```

将输出的绝对路径填入 `private/config/tools.php` 的 `document_python`。Windows 可以使用正斜杠，例如 `C:/apps/private-AI/private/.venv-documents/Scripts/python.exe`。保证 `tools_enabled` 已启用。Linux 虚拟环境的可执行文件一般位于 `bin/python`。文档处理的效果取决于格式和内容，可用文字型 PDF 或普通 `.docx` 验证。

## 启用 RAG 和本地 MCP

在 Windows PowerShell 中运行 `./private/scripts/install-rag.ps1`。脚本安装 Python 依赖和下载经过校验的本地嵌入模型。把 `private/config/tools.php` 中的 `rag_enabled` 改为 `true`。Linux 等系统可用 `private/workers/requirements-rag.txt` 创建虚拟环境，按安装脚本所列的版本和 SHA-256 准备 `model.onnx` 和 `tokenizer.json`，再配置 `rag_python` 为绝对路径。

在一个会话里发送文字文档，然后问文档中具体条款或数字。首次查询建立向量索引，后续查询复用索引。返回的片段带有来源文件和字符范围。图片可随消息交给视觉模型。扫描 PDF 的原生输入需供应商支持，并在 `native_pdf_models` 中配置对应模型。

MCP 使用 stdio，由部署者选择账号和会话。完整安装说明、可检索范围、测试方法及演示见 [文档问答和 MCP](private/docs/rag.md)。

## 用 Nginx 部署

1. 将仓库放在专用目录，保证 PHP 进程可以读应用代码、写 `private/storage/`。示例把 Web 根目录固定为 `web/`，同级的 `private/` 和 Git 元数据在该根目录之外。
2. 将 [Nginx 示例](private/deploy/nginx.example.conf) 加入 Nginx 的 `http` 块，替换 `root`。Windows 上可在另一个终端用 `php-cgi.exe -d upload_max_filesize=48M -d post_max_size=52M -b 127.0.0.1:9101` 启动一个 FastCGI 进程。部署时可使用多个 Windows FastCGI 进程配合 `upstream`，或在 Linux 使用多进程 PHP-FPM，并调整 `fastcgi_pass`、`php.ini` 和超时。
3. 运行 `nginx -t`，再按部署方式重载配置。示例默认监听 `127.0.0.1:8080`。外网部署时配置域名和 HTTPS，保持 FastCGI 仅供本机访问。若自行配置为 `/chat/` 子路径，同时将 `session_cookie_path` 改为 `/chat/` 并匹配 Nginx 路由。
4. 启动后台生成进程。验证 `/` 返回页面，静态文件可载入，`/private/config/app.php` 和 `/.git/config` 返回 403 或 404。

## 问题排查

| 现象 | 检查 |
| --- | --- |
| 首页返回 404 | 核对 Nginx 的 `root` 和访问路径。示例站点入口为 `/`。 |
| 上传返回 413 | 检查 Nginx 的 `client_max_body_size` 以及 PHP 的 `upload_max_filesize`、`post_max_size`。 |
| 任务一直等待后台处理 | 确认至少一个 PHP CLI 后台进程在运行，并使用和网站相同的项目目录、配置和 SQLite 数据库。 |
| 账号可用，聊天无法连接 | 核对密钥、基础地址、TLS 证书、模型 ID 及供应商的 Responses 支持情况。 |
| 工具调用后返回 `function_call_output requires call_id` | 检查供应商是否支持 HTTP Responses 的多轮工具调用。应用会在工具结果中带上对应 `call_id`。如果仅普通聊天可用，可暂时关闭 `tools_enabled`，并向供应商确认完整工具调用兼容性。 |
| 大文档只找到部分内容 | 查看 [RAG 文档](private/docs/rag.md) 中的抽取上限与检索窗口。可以让模型针对明确页码、章节或文件继续读取。 |

## 开发验证

在没有真实账号和上传文件的副本里运行。例如使用 `php private/tests/SkillLibraryTest.php` 验证技能读取，使用 `php private/tests/ResponsesRelayTest.php` 检查 Responses 请求。前端测试需要 Node.js 和 npm。

```powershell
npm ci --prefix private/vendor-js
node --test (Get-ChildItem private/tests -File -Filter *.cjs).FullName
```

安装 RAG 依赖和模型后，可运行 `php private/tests/RagIntegrationTest.php`。测试的中转服务使用合成数据。

发布时仅提交示例配置与源码。生产账户、API 密钥、会话记录、上传文件、日志和模型缓存都由各实例单独保管。预览依赖的许可见 [第三方说明](web/assets/vendor/THIRD-PARTY-NOTICES.txt)。
