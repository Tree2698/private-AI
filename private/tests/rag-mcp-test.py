"""Exercise real MCP stdio against the disposable database owned by RagIntegrationTest."""
import asyncio
import sys
from datetime import timedelta
from pathlib import Path

from mcp import ClientSession, StdioServerParameters
from mcp.client.stdio import stdio_client


async def main() -> None:
    database, owner, chat, file_id = sys.argv[1:]
    command = StdioServerParameters(
        command=sys.executable,
        args=['-X', 'utf8', str(Path(__file__).resolve().parents[1] / 'workers' / 'rag_mcp.py'),
              '--database', database, '--account-id', owner, '--chat-id', chat],
    )
    async with stdio_client(command) as (source, target):
        async with ClientSession(source, target, read_timeout_seconds=timedelta(seconds=15)) as client:
            await client.initialize()
            tools = await client.list_tools()
            assert [tool.name for tool in tools.tools] == ['search_files']
            result = await client.call_tool('search_files', {
                'query': 'On a business trip, what is the nightly hotel reimbursement limit?',
                'file_id': file_id,
                'top_k': 2,
            })
            assert not result.isError and result.structuredContent, result
            hit = result.structuredContent['hits'][0]
            assert '560 元' in hit['text'] and hit['file_id'] == file_id and hit['start_char'] > 30000, hit
            result = await client.call_tool('search_files', {'query': 'hotel', 'file_id': '0' * 32})
            assert result.structuredContent['hits'] == []


if __name__ == '__main__':
    asyncio.run(main())
