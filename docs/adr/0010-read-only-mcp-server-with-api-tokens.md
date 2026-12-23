# ADR-0010: Read-only MCP server with API tokens

- Status: Accepted
- Date: 2026-12-23
- Deciders: Maintainers

## Context

The Observer knows which projects run which CMS, PHP, database and
package versions, which of them are insecure and what blocks their
next upgrade. Questions like "which projects use this package in a
version an advisory names?" or "which TYPO3 projects can't be upgraded
yet?" meant clicking through several pages. AI agents such as Claude
answer them when they can read the data, through the Model Context
Protocol (MCP).

The Observer has one kind of login (a user with password and optional
two-factor authentication) and site tokens that only push reports.

## Decision

The Observer runs an MCP server at `/mcp` (`symfony/mcp-bundle`,
streamable HTTP) with read-only tools: projects, packages, security
issues and the upgrade check. Nothing can be changed through it.

Agents authenticate with API tokens that a user creates and revokes in
the settings. Only the token's SHA-256 hash is stored, like the site
tokens; the plain text is shown once. A separate stateless firewall
accepts only these tokens on `/mcp`: a token opens no page of the web
interface, a web session doesn't open the MCP endpoint. API tokens start
with `cmso_api_`, so that people and secret scanners recognise them. The
endpoint is throttled per token and per IP address (`symfony/rate-limiter`),
before the firewall, so rejected tokens count too. The endpoint
answers only for the host of `DEFAULT_URI` (the SDK's protection against
DNS rebinding).

Tools answer with arrays built field by field, never whole entities, and
with enum values instead of translated labels.

## Consequences

- Positive: Agents answer questions across all projects; the tools
  reuse the services behind the pages, e.g. the upgrade check.
- Negative: A token reads everything the user sees and bypasses two-factor
  authentication; it is as sensitive as a password. Whatever an agent
  reads is sent to its AI provider.
- Neutral: Clients that need OAuth can't connect yet. Writing tools,
  e.g. starting an upgrade calculation, would need a new decision.

## Alternatives considered

- OAuth 2.1 with dynamic client registration: what some clients expect,
  but far more to build and run than tokens, which the agents used so far
  accept as a header.
- The STDIO transport (`bin/console mcp:server`): only reaches an
  Observer on the agent's own machine.
- Storing `phpinfo()` output with each report to answer questions about
  PHP settings: the clients report from the command line (TYPO3: a
  scheduler command, WordPress: WP-Cron, sometimes WP-CLI), whose
  settings can differ from those of the web server, e.g. for
  `session.*`, so a check could give the all-clear wrongly. Its
  environment variables often hold credentials. Not part of this
  decision.

## Links

- [ADR-0001](0001-record-architecture-decisions.md)
- [Model Context Protocol](https://modelcontextprotocol.io)
- [Symfony MCP Bundle](https://github.com/symfony/mcp-bundle)
