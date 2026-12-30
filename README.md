<p align="center">
  <a href="https://glama.ai/mcp/servers/evolution-cms/evo-mcp">
    <img src="https://glama.ai/mcp/servers/evolution-cms/evo-mcp/badges/card.svg" alt="eMCP for Evolution CMS quality and maintenance score on Glama">
  </a>
</p>

<p align="center">
  <a href="https://packagist.org/packages/evolution-cms/emcp"><img src="https://img.shields.io/packagist/v/evolution-cms/emcp?label=version" alt="Latest Stable Version"></a>
  <a href="https://github.com/evolution-cms/evolution"><img src="https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FSeiger%2FsLMS%2Fmain%2Fcomposer.json&amp;query=%24.require%5B%27evolution-cms%2Fevolution%27%5D&amp;label=CMS&amp;prefix=Evolution%20&amp;color=brightgreen" alt="Evolution CMS version requirement"></a>
  <a href="https://packagist.org/packages/evolution-cms/emcp"><img src="https://img.shields.io/packagist/stars/evolution-cms/emcp" alt="Stars"></a>
  <a href="https://packagist.org/packages/evolution-cms/emcp"><img src="https://img.shields.io/packagist/dt/evolution-cms/emcp" alt="Total Downloads"></a>
  <a href="https://packagist.org/packages/evolution-cms/emcp"><img src="https://img.shields.io/packagist/l/evolution-cms/emcp" alt="License"></a>
  <img src="https://img.shields.io/badge/made_in-Ukraine-ffd700.svg?labelColor=0057b7" alt="Made in Ukraine">
</p>

# eMCP for Evolution CMS

`eMCP` is the [Evolution CMS](https://github.com/evolution-cms/evolution) integration layer for `laravel/mcp`.

It adapts Laravel MCP to Evo runtime with:
- Evo-native config publishing
- manager ACL and sApi scope controls
- optional async dispatch through sTask
- no Laravel app skeleton requirement
- Evo domain MCP tools for document tree (`SiteContent` + TVs)

Implementation starts with a strict MVP gate:
- web transport
- manager mode
- `initialize` + `tools/list`

Design style:
- contract-first (`TOOLSET.md` + validators)
- declarative config-first server registry (`config/mcp.php`)
- explicit handler pipeline (`validate -> authorize -> query -> map -> paginate`)

If you need full architecture and contracts, see `DOCS.md` (EN) or `DOCS.uk.md` (UA).
Public canonical tool contract: `TOOLSET.md`.
Versioning and BC policy: `PRD.md` (`API Stability Policy` section).
Operations runbook: `OPERATIONS.md`.

## Requirements
- Evolution CMS 3.5.2+
- PHP 8.3+
- Composer 2.2+
- `seiger/sapi` 1.x (installed as dependency; only used when `auth.mode = sapi_jwt`)
- `seiger/stask` 1.x (from 1.0.10) or 2.x, installed as dependency (2.x needs PHP 8.4)

## Install
From your Evo `core` directory:

```bash
cd core
php artisan package:installrequire evolution-cms/emcp "*"
php artisan migrate
```

## Quick Start (Internal + External)
The default contract is concept-agnostic and follows Laravel MCP behavior first.

1. Create your MCP server/tool classes:

```bash
php artisan make:mcp-server ContentServer
php artisan make:mcp-tool HealthTool
```
Generated classes are placed in `core/custom/app/Mcp/...`.

2. Register server in `core/custom/config/mcp.php` (`servers[]`).
3. Test manager/internal route:
- `POST /{manager_prefix}/{handle}` with manager session + permission `emcp`.
4. Enable external API mode (if `sApi` installed):
- keep `mode.api=true` in `core/custom/config/cms/settings/eMCP.php`
- call `POST /{SAPI_BASE_PATH}/{SAPI_VERSION}/mcp/{handle}` with Bearer JWT and required `mcp:*` scopes.
- get JWT from `POST /{SAPI_BASE_PATH}/{SAPI_VERSION}/token` (sApi token endpoint).
5. Optional async:
- set `queue.driver=stask`, ensure `sTask` installed, use dispatch endpoint for long-running jobs.

## Personal access tokens (default API auth)
Since this version the API endpoint needs **no extra packages**: a manager user creates a
personal access token and every request runs **as that user**, with that user's role,
permissions and document groups — exactly as if they were logged into the manager.

1. Give the role the `emcp` permission (admins have it after `migrate`).
2. Open **Tools → MCP tokens** in the manager (`{manager_url}/emcp/tokens`), or run
   `php artisan emcp:token:create <username> --scopes=mcp:read,mcp:call --expires=90`.
3. Connect the agent:

```bash
claude mcp add --transport http --scope user example-com https://example.com/mcp/content --header "Authorization: Bearer <token>"
```

```toml
# Codex ~/.codex/config.toml
[mcp_servers.example-com]
url = "https://example.com/mcp/content"
bearer_token_env_var = "EXAMPLE_COM_MCP_TOKEN"
```

A client that loads every tool definition into the conversation can use `/mcp/compact` instead: all tools behind six. See [Compact server](docs/compact.md).

Use a separate connection name and token environment variable for each site. **Tools → MCP tokens** generates both from the endpoint hostname.

ChatGPT and other chats that cannot send a fixed token can sign in through OAuth instead: see [OAuth sign-in](docs/oauth.md).

Scopes narrow a token, never widen the user: `mcp:read` (list/read), `mcp:call` (read-only
tools), `mcp:write` (`evo.write.*` tools, also gated by `security.enable_write_tools`),
`mcp:destructive` (extension tools that delete data, also gated by
`security.enable_destructive_tools`), `mcp:code` (saving snippets, plugins and `@EVAL`-style
bindings, also gated by `security.enable_code_tools` and a snippet/plugin/module permission),
`mcp:spend` (calls that can cost money, also gated by `security.enable_spend_tools`; no other scope includes it),
`mcp:admin`. Tokens are stored hashed, can expire, and are revoked from the same page or with
`emcp:token:revoke`. `emcp:token:list` shows what exists.

`auth.mode` in `core/custom/config/cms/settings/eMCP.php` selects `pat` (default), `sapi_jwt`
(seiger/sapi JWT, now also impersonating the JWT user) or `none`.

## Try it in Docker
```bash
cd docker && docker compose up --build      # prints the site URL and a ready-made token
EVO_EXTRAS=elcreator/aimage AIMAGE_API_KEY=... docker compose up --build   # with extras
docker/smoke.sh                             # runs an end-to-end check against it
```

## Claude Code skills
The repository is a Claude Code plugin marketplace. Its skills teach an agent how to use the
tools: `emcp` (documents, elements, users, cache, extending) and the extras' own plugins.

```bash
claude plugin marketplace add evolution-cms/eMCP
claude plugin install emcp@evolution-cms
claude plugin install aimage@evolution-cms   # example - optional, with elcreator/aimage
```

Other agents can use `skills/evolution-cms-mcp/SKILL.md` directly. An extra that adds tools
ships its skill in its own `skills/` folder with a `.claude-plugin/plugin.json`, and is listed
in `.claude-plugin/marketplace.json`.

## Documentation

- [Configuration](docs/configuration.md): published config and stubs, registering servers, access model, async dispatch
- [Tools](docs/tools.md): Evo domain tools, write tools, tools from other extras
- [Extras](docs/extras.md): installing and removing Extras over the API, credentials for the worker
- [Commands](docs/commands.md): Artisan commands, third-party servers, operational commands
- [Testing and verification](docs/testing.md): install verification, repository checks, the demo runtime
- [Architecture](docs/architecture.md): design philosophy, ecosystem interop
- [Security](docs/security.md): security notes and defaults
- [Videos](docs/videos.md)
- [DOCS.md](DOCS.md): full architecture and contracts ([DOCS.uk.md](DOCS.uk.md) in Ukrainian)
- [TOOLSET.md](TOOLSET.md): public canonical tool contract
- [PRD.md](PRD.md): versioning and BC policy
- [OPERATIONS.md](OPERATIONS.md): operations runbook
- [EXTRA_CI.md](EXTRA_CI.md): CI for extras that contribute tools

## Videos

[![An MCP client updates a page; the change shows on the site and in the manager log](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-mcp/09-write-update.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-mcp/09-write-update.mp4)

More: [all 20 demo clips](docs/videos.md)

## Contributing and security

See [CONTRIBUTING.md](CONTRIBUTING.md). Report vulnerabilities as described in [SECURITY.md](SECURITY.md).

## License
MIT (`LICENSE`).
