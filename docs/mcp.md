# MCP server for AI agents

The Observer offers its data to AI agents such as Claude through the
[Model Context Protocol](https://modelcontextprotocol.io) (MCP), read-only
([ADR-0010](adr/0010-read-only-mcp-server-with-api-tokens.md)). An agent
can then answer questions like:

- "Which projects use `georgringer/news` below 12.3.2?"
- "Which projects have a known security issue?"
- "Are there show-stoppers in project X that prevent the next TYPO3 upgrade?"
- "List all TYPO3 projects whose upgrade is currently blocked."

## Tools

| Tool | Answers with |
|---|---|
| `list_projects` | The projects, filtered by name, CMS or SLA: CMS, PHP and database versions, whether they are outdated or insecure, package counts |
| `get_project` | One project with all its packages, their versions, status and matched advisory |
| `find_projects_by_package` | The projects with a package, by extension key, plugin slug or Composer name, optionally in versions matching a Composer constraint |
| `list_security_issues` | The projects with an insecure CMS, PHP or database version or insecure packages |
| `get_upgrade_check` | The [upgrade check](upgrade-calculations.md#upgrade-check) of a TYPO3 or WordPress project |
| `list_upgrade_blockers` | The TYPO3 projects with show-stoppers or a PHP or database version below the minimum of their next major (or a given one), and those it couldn't check |

## Setup

1. Create a token under **Settings → API tokens** (user menu). It is shown
   once; only its hash is stored.
2. Add the server to the agent: the URL is the Observer's address with
   `/mcp`, the token goes into an `Authorization: Bearer <token>` header.

Claude Code:

```bash
claude mcp add --transport http cms-observer https://observer.example.com/mcp \
    --header "Authorization: Bearer <token>"
```

Claude Desktop and claude.ai: add a custom connector with the same URL,
sign-in method "API key", sent as "Authorization: Bearer". Custom
connectors connect from Anthropic's servers, not from your computer, so
the Observer must be reachable from the internet on port 443; Claude
Code connects from the machine it runs on.

The endpoint only answers for the host of `DEFAULT_URI`
([installation](installation.md)), so set it to the address agents use.

## Security

- A token reads everything its user sees, without the two-factor code.
  Keep it like a password, one per agent or device, and revoke it in the
  settings when it is no longer needed. The settings show when each token
  was last used.
- What an agent reads goes to its AI provider. Check whether that is
  acceptable for the data of your clients.
- A token opens no page of the web interface, and nothing can be changed
  through the MCP server.
- API tokens start with `cmso_api_`, so secret scanners find a leaked one
  with a rule like `cmso_api_[0-9a-f]{64}`.
- The endpoint takes 60 requests a minute per token and 120 per IP
  address, then answers `429 Too Many Requests` with `Retry-After`. That
  stops a runaway agent and guessing tokens, not a DDoS attack: limit
  requests in the web server or proxy in front of the Observer for that,
  e.g. with nginx's `limit_req`.
