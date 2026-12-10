# Connecting an assistant (MCP)

Claude, ChatGPT, Cursor and any other client that speaks the Model Context Protocol
can work in a Planvio workspace as you.

The connection uses your permissions. It can create tasks, update projects, read
what you can read and refuse what you cannot. It does not get a separate account.
If you cannot delete a project, the connection cannot either. A call runs
immediately, the way a click in Planvio does. The in-app assistant's approval
cards are a separate switch and do not sit in front of this connection.

---

## Create the connection

1. Open **Profile → Security**.
2. Under **Connect an assistant**, choose Claude, ChatGPT, Cursor or another client.
3. Copy the config block. It is shown once. Planvio keeps only a hash of the token.

The block looks like this, with your site and your token filled in:

```json
{
  "mcpServers": {
    "planvio": {
      "url": "https://planvio.example/api/mcp?workspace=acme",
      "headers": {
        "Authorization": "Bearer 1|paste-the-token-here"
      }
    }
  }
}
```

`workspace` is the slug from your Planvio address, the part after `/w/`. If you
belong to one workspace it is filled in for you. If you belong to several, the
query parameter chooses which one the client acts in.

## Where each client puts it

| Client | Where |
|---|---|
| Cursor | `~/.cursor/mcp.json`, or the project `.cursor/mcp.json` |
| Claude Desktop | Settings → Developer → Edit Config, under `mcpServers` |
| Claude Code | the same `mcpServers` block in its MCP settings |
| ChatGPT | Settings → Apps → Advanced settings → Developer mode, then add an MCP server with the URL and the bearer token |

Revoke the connection from the same Security page, in the token list. Anything
still using it stops immediately.

## What it can call

The tools are the same ones the in-app assistant uses: search and read projects,
tasks, the wiki and reports, and create or update the records you are allowed to
change. A call is recorded as an AI run with the trigger **MCP**, attributed to you.

The endpoint is `POST /api/mcp`. It speaks streamable HTTP JSON-RPC. A browser
can open `GET /api/mcp` to confirm the address; that page does not accept a token
and does not return workspace data.

Send the token as `Authorization: Bearer`. Name the workspace with the
`X-Planvio-Workspace` header or with `?workspace=`. When both are missing and you
belong to exactly one workspace, that workspace is used.
