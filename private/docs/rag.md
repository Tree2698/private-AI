# Private AI 文档问答

在当前会话上传带文字的文件，发送后直接问文档里的问题。例如把「订酒店的费用限额是多少」用于包含差旅办法的附件。聊天显示「检索文件」时，模型正在调用 `search_files`。返回的证据带文件名、片段编号、提取文本字符范围和余弦相似度，回答可引用文件名和片段编号。

```mermaid
flowchart LR
    A[已发送附件和生成文件] --> B[PHP 验证账号与会话归属并提取文字]
    B --> C[LangChain 递归分块]
    C --> D[multilingual-e5-small ONNX 多语言向量]
    D --> E[SQLite 和 sqlite-vec]
    Q[用户问题] --> S[聊天 Agent 调用 search_files]
    S --> E
    E --> R[Top-K 证据与片段出处]
    R --> T[流式回答]
    M[本地只读 MCP 客户端] --> E
```

- 分块大小 360 字符，目标重叠 65 字符，保留原文字符位置。同一文件内的重复片段只存一次。嵌入模型在本机 CPU 上生成归一化的 384 维向量。搭建环境时下载模型，运行时嵌入和数据库检索都在本机。现有中转服务负责生成回答，收到所检索的片段及对话上下文。
- SQLite 持久化向量、文本和来源。查询先按账号、会话和可选文件 ID 过滤，再由 sqlite-vec 执行精确余弦相似度排序。首次查询按需建立索引，之后复用索引。文件或会话删除时由 SQLite 外键同步清理索引，包括触发容量上限的文件淘汰。
- 模型每次最多召回 8 个片段。未指定文件时，默认覆盖当前会话最近的 24 个非图片文件。单文件最多索引前 16 万字符，单次最多准备 32 万字符的新文本。超出本批准备预算的文件，随后检索会继续建立索引，也可指定文件 ID。大型二进制文档和归档回退到已有的文本提取范围。图片由视觉输入处理。扫描 PDF 需要兼容原生 PDF 输入的模型。需要核对长原文、精确编辑 Word 或找特定压缩包成员时，可调用现有的读取和检查工具。
- PHP 以固定命令启动 Python 子进程，输入和输出有长度限制。Python 写入索引前再次检查文件归属，检索 SQL 在排序前校验账号与会话。文件内容和检索结果是非可信资料。Python、模型和索引均位于 Web 根目录 `web/` 之外。

## 部署

Windows 上在仓库根目录执行 `./private/scripts/install-rag.ps1`，可以用 `-Python` 指定 Python 3.10 或更高版本的可执行文件。脚本使用隔离的 `.venv-rag` 环境，安装 `workers/requirements-rag.txt` 中的依赖，并按固定修订下载和校验 ONNX 模型、分词器。可用 `-ModelHost` 和 `-PipIndex` 指定镜像。启动 Chat PHP 后在私有配置 `config/tools.php` 中启用 `tools_enabled` 和 `rag_enabled`。跨平台部署时用 `rag_python` 指定虚拟环境里的可执行文件路径。

技术依赖与模型来源为 [LangChain 文本分块](https://docs.langchain.com/oss/python/integrations/splitters/recursive_text_splitter)、[sqlite-vec](https://github.com/asg017/sqlite-vec)、[multilingual-e5-small 模型](https://huggingface.co/intfloat/multilingual-e5-small)、[Xenova ONNX 构建](https://huggingface.co/Xenova/multilingual-e5-small)和 [MCP Python SDK](https://github.com/modelcontextprotocol/python-sdk)。可选的本地 MCP 适配器使用 FastMCP，聊天使用应用自身的工具调度。Dify 属于后续可选集成。

## MCP 演示

在受信任的本地运行环境中，为 MCP 客户端配置可执行文件 `.venv-rag/Scripts/python.exe` 和以下参数，路径换成绝对路径。账号 ID 和会话 ID 由服务器操作者指定，工具调用只能传搜索词、文件 ID 和返回条数。示例会话先在 Private AI 中完成一次检索以建立索引。演示使用合成文档和专用会话。

```text
-X utf8 <仓库绝对路径>/private/workers/rag_mcp.py --account-id <账号ID> --chat-id <会话ID>
```

客户端通过 `tools/list` 发现 `search_files`，用 `tools/call` 获取结构化结果。MCP 通过 stdio 使用只读数据库连接。

## 验证与简历

`tests/RagIntegrationTest.php` 用隔离 SQLite 和合成文件运行真实分块、ONNX 嵌入、向量检索、数据删除及 MCP stdio。测试文档的证据在第 34,101 个字符，超出原先 30,000 字预览。中文改写问句与英文问题都在首条命中正确证据，模拟的 Responses 服务收到真实工具结果后生成带来源的回复。已有附件后续检索复用向量。该验证衡量这组合成样本的行为。

> 为 Private AI 实现会话级文档问答。使用 Python、LangChain、ONNX Runtime 和 SQLite/sqlite-vec 构建多语言 RAG，接入 Agent 工具调用与 SSE 流式回复，支持段落来源追踪、历史文件按需索引、账号和会话隔离及删除同步。以 FastMCP 暴露本地只读检索工具，验证中文改写和英文问句对同一中文文档证据的召回。
