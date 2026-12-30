# Compact server

`/mcp/compact` serves every tool of `/mcp/content`, those of extras included, behind at most six. The tool list of the client stays the same size however many extras the site has.

```bash
claude mcp add --transport http example-com https://example.com/mcp/compact --header "Authorization: Bearer <token>"
```

| Tool | Runs | Scopes (plus those of the operation) | Listed when |
|---|---|---|---|
| `evo.tools.search` | nothing: finds operations | `mcp:read`, `mcp:call` | always |
| `evo.tools.read` | operations that change nothing | `mcp:call` | always |
| `evo.tools.write` | changes of the site or a connected service | `mcp:write` | write tools are on |
| `evo.tools.destructive` | deleting, irreversible overwriting | `mcp:write`, `mcp:destructive` | write and destructive tools are on |
| `evo.tools.spend` | calls that can cost money | `mcp:spend` | spend tools are on |
| `evo.tools.code` | storing code the server executes | `mcp:write`, `mcp:code` | write and code tools are on, and the manager may edit code |

## Which one to use

Clients that load tool definitions on demand (Claude Code with its tool search) work well with `/mcp/content`: they already keep the list out of the context. Use `/mcp/compact` for clients that put every definition into each conversation, or that limit the number of tools. Connect one of the two, not both.

Measured with 145 tools of eMCP and twelve extras, in Claude Code (Sonnet, one question about the site):

| Connection | `tools/list` | Added to the context before the first question | Model turns for one question |
|---|---|---|---|
| `/mcp/content`, every definition loaded | 189 KB, 10 pages | about 57,000 tokens | 2 |
| `/mcp/content` with Claude Code's own tool search | the same, kept outside the context | about 3,000 tokens | 3 |
| `/mcp/compact`, every definition loaded | 4 KB, 1 page | about 2,000 tokens | 3 |
| `/mcp/compact` with Claude Code's own tool search | 4 KB, 1 page | about 1,000 tokens | 4 |

A search adds its answer, about 8 KB for five full definitions; `names` with one name adds one definition.

## Finding and calling an operation

`evo.tools.search` without arguments lists the packages and how many operations of each kind they have. With `query` (English keywords), `package`, `category` or `names` it returns full definitions: description, the original `inputSchema` and `outputSchema`, annotations, scopes, categories and the gateway to use. `detail: "names"` gives one line per operation instead.

```json
{"name": "evo.tools.search", "arguments": {"query": "refund request", "limit": 3}}
{"name": "evo.tools.read", "arguments": {"name": "evo.content.get", "arguments": {"id": 12}}}
```

A gateway takes one operation per call. The answer is the one the tool itself gives, structured content included.

Search returns only what the caller may use: the site switches, deny lists, the manager's permissions and the scopes of the token all count. `/mcp/content` differs in one point: there a missing scope does not hide a tool.

### Search by meaning

By default the search matches words. With [aEvoAST](https://github.com/elcreator/aEvoAST) 0.2.5 or newer and its embedder (Ollama with `bge-m3` on your own server) it also finds operations by meaning: "give the money back to the buyer", or a question in Russian or Ukrainian.

```bash
cd core
php artisan package:installrequire elcreator/aevoast "*"
php artisan cache:clear-full           # after a change of config/aevoast.php or .env
php artisan emcp:search:index          # once, and after an extra was installed or updated
```

The first run takes a few minutes without a GPU; later ones embed only what changed. A search takes about 0.2 s longer, and up to 10 s once when Ollama has to load the model again. A tool without a vector, a missing index or an embedder that does not answer leaves the search by words. The search text goes to the embedder, so a remote one is used only with `AST_ALLOW_REMOTE_LOCAL=true`. A host given by name, such as the Ollama service of a Docker network, counts as remote. If you allow a remote one that charges per request, every search costs a fraction of a cent under `mcp:read` alone: eMCP does not treat it as spending, since you chose it for the site. `--clear` removes the index.

Measured with 145 operations of twelve extras (the weight of words was chosen on the same questions), the right operation among the first five (and first): new questions 18 (9) of 26 by words, 20 (15) with meaning; Russian and Ukrainian questions 0 of 12 and 11 (10).

## Rules

- **The operation is judged, not the gateway.** Site switches, `deny_tools`, permissions, scopes, rate limits, queued calls and the audit log see the name and arguments of the operation inside, through the same code as a direct call. Search and skills authorise nothing.
- **Every condition must hold.** An operation can write, delete, store code and cost money at once; then it needs the switch and scope of each.
- **The highest category decides the gateway:** read < write < destructive < spend < code. Code is the highest because a snippet can delete data and spend money too, while a refund stores no code. It is judged with the arguments: `evo.settings` reads, with `set` it writes; saving a snippet is code, a chunk is a write. Through a lower gateway the call is refused as `emcp.wrong_gateway`, and the answer names the right one. A higher gateway may carry a lower call, but still asks for its own scopes.
- A tool that asks `CallPermissions` whether this call may destroy or spend hears no more than its gateway covers.
- Arguments are checked against the `inputSchema` of the operation before it runs (`invalid`, with `errors`).
- `deny_tools` of the site and of the `content` server hold here too; the entry of the `compact` server can deny more, a gateway included.
- The audit log has the operation in `extra.tool` and the gateway in `extra.gateway`; a refusal by the gateway is in `extra.refused`.

## Configuration

The server is on by default. A site whose `core/custom/config/mcp.php` was published before it existed gets it as well, with the options of its `content` server. To change or close it, add an entry:

```php
[
    'handle' => 'compact',
    'transport' => 'web',
    'route' => '/mcp/compact',
    'class' => \EvolutionCMS\eMCP\Servers\CompactServer::class,
    'enabled' => false,
],
```
