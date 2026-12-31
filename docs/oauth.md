# OAuth sign-in for ChatGPT

Install and configure `evolution-cms/eoauth2server` on the same Evo site to allow OAuth sign-in for the API endpoint. Register the MCP client's exact callback URL and provide the client credentials in its connection settings. Point the client at `https://your-site.example/mcp/content`. The user signs in to the Evo manager and approves the requested scopes before the client can call tools.

OAuth runs with the signed-in manager's existing eMCP permissions. Personal access tokens continue to work in `pat` mode. Set `auth.oauth.enabled` to `false` to turn OAuth sign-in off.

OAuth needs the site at the root of its host: a site in a subfolder (`https://example.com/cms/`) uses personal access tokens. `route.api_prefix` may contain letters, digits, `-`, `_` and `/`; with other characters (`v1.0/mcp`) tokens work, and OAuth is not offered and says so in the log.

## Scopes

An OAuth client can be granted the same scopes as a personal access token. `mcp:read` and `mcp:call` are the default.

This needs an eOAuth2Server whose approval page lets the manager tick each permission (it announces `ResourceRegistry::CHOOSES_SCOPES`). An older version grants everything a client asks for on a plain **Allow**, so eMCP offers it `mcp:read` and `mcp:call` only: chats can read and call read-only tools, and write calls are refused until eOAuth2Server is updated. A grant keeps the scopes it was issued with, so a chat approved on such a version before eMCP offered the defaults only may hold all six: disconnect it under **Connected apps** after updating eOAuth2Server and connect it again.

| Scope | Allows | Switch on the MCP settings page |
|---|---|---|
| `mcp:read` | List tools and read resources | |
| `mcp:call` | Call read-only tools | |
| `mcp:write` | Call tools that change the site | Allow write tools |
| `mcp:destructive` | Call tools that delete data | Allow destructive tools |
| `mcp:code` | Save code that runs on the server | Allow writing backend code |
| `mcp:spend` | Call tools that can cost money | Allow tools that spend money |
| `mcp:admin` | Use administrative methods, such as `admin/extras/*` | Allow installing Extras over the API (install and uninstall only) |

- The switches are in **Tools → MCP settings**. They are off by default, apply to the whole site, and cover OAuth clients and tokens alike. There is no separate switch for OAuth writes. A granted scope does nothing while its switch is off, and `tools/list` leaves out the tools behind it.
- Switches do not change grants. A chat approved with `mcp:write` can write again, without a new approval, as soon as **Allow write tools** is turned back on. To take a scope away from one chat, disconnect it under **Connected apps** and connect it again with fewer permissions; approving it again without disconnecting leaves the old connection in place.
- Destructive tools, code and Extras changes also need **Allow write tools**. Installing an Extra needs `mcp:admin` and `mcp:write`; uninstalling one also needs `mcp:destructive` and **Allow destructive tools**.
- `mcp:write` includes `mcp:call` and `mcp:read`. `mcp:destructive` and `mcp:code` include `mcp:write`. `mcp:call` includes `mcp:read`. `mcp:spend` includes `mcp:call` and `mcp:read`; no scope includes `mcp:spend`, so a chat connected before it existed has to be disconnected and connected again to spend. Grant `mcp:code` with more care than any other scope: stored code can do everything the site can, spending included.
- The scopes of an OAuth grant are always checked, even when `auth.require_scopes` is `false`.
- A `401` answer names every scope of the endpoint. A `403 scope_denied` answer names the scopes the client already has plus the missing ones, so the client can ask for all of them again.

Keep the standard values of `auth.write_scope`, `auth.destructive_scope`, `auth.code_scope` and `auth.spend_scope`. A renamed scope cannot be granted through OAuth or to an `emcp_` token, so calls that need it are refused.

## Connected apps

When OAuth sign-in works and the installed eOAuth2Server is recent enough, **Tools → MCP tokens** shows two more blocks. Without either, they are hidden.

- **Connected apps** lists the apps you approved for an MCP endpoint of this site: app, host, scopes, when it was approved and last used. **Disconnect** ends one connection after a confirmation. You see and end your own connections only. Connections to other resources of the site are not listed here. The scopes shown include the ones a granted scope brings with it.
- **Client ID for a chat** is for chats that ask for a client ID and secret (Gemini, Le Chat and others). Pick an enabled app and, for apps that register a callback pattern, paste the exact callback URL the chat shows. The client ID and secret are shown once, like a token. Your own clients are listed and can be deleted, which ends their connections.

With OAuth sign-in, the first block of **Tools → MCP tokens** is the endpoint address to give ChatGPT, Claude and other chats, with a **Copy** button and where each chat takes it. The Claude Code and Codex snippets, a new token and a new client secret have a **Copy** button too. **MCP tokens** and **MCP settings** link to **OAuth access** when eOAuth2Server is installed (for managers with the `settings` permission), and an eOAuth2Server with `ResourceRegistry::addPage()` links back to them.

A request to `/mcp/content/` (with a trailing slash) is accepted as the same resource. A `401` answer points to the address without the slash.
