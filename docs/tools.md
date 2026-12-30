# Tools

The tools below are served one by one on `/mcp/content`, and as operations behind six tools on [`/mcp/compact`](compact.md).

## Evo Domain Tools
- Implemented now: `evo.content.search|get|tree|ancestors|siblings`
- [Migration from toolset 1.0](../TOOLSET.md#migration-from-toolset-10).
- TV-aware queries via structured `with_tvs`, `tv_filters`, `tv_order`
- `evo.model.list|get` implemented with per-model explicit allowlist projection and sensitive-field defense-in-depth blacklist

[![Reading content: tree, search, get](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-mcp/05-read-content.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-mcp/05-read-content.mp4)

[![TV-aware search and tree navigation](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-mcp/06-read-tvs-navigation.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-mcp/06-read-tvs-navigation.mp4)

## Logs, settings and the publication schedule
`evo.logs` and `evo.settings` are off until an administrator turns on **Allow reading logs and settings** on the **MCP settings** page (`security.enable_system_tools`). From then on they are listed for every token and connected app whose manager has the permission, those issued earlier included.

- `evo.logs`: `type: manager` shows who did what in the manager (permission `logs`), `type: events` shows errors, warnings and notices of the site (permission `view_eventlog`). Pass `id` for the full text of one event. Credentials are masked where eMCP recognises them, so treat the log as sensitive all the same. `search` looks at the text the tool shows, in the latest 2000 entries that fit the other filters; when `meta.truncated` is true, narrow `from` and `to`.
- `evo.settings`: reads the system settings and the versions and state of Evo, PHP, OPcache and the database (permission `settings`). `set` changes settings and needs write tools on and the `mcp:write` scope. By default only everyday settings are writable: site name and status, start and error pages, defaults for new documents, friendly URLs, timezone, image sizes. Add your own in `core/custom/config/cms/settings/eMCP.php`:

```php
'domain' => ['settings' => [
    'readable' => ['shop_currency'],
    'writable' => ['client_*'],
]],
```

  `writable` settings are readable too. Security, code, file, mail and secret settings cannot be made writable. Values of settings outside the built-in list and `readable`, such as those of extras, are not shown: the tool answers `readable: false`. Settings whose name looks like a secret stay closed even when listed.
- `evo.content.search` with `scheduled: true` lists what will be published or unpublished and when. Change the time with `evo.write.content.update`: `{"id": 12, "fields": {"pub_date": "2027-01-31T09:00"}}`; `0` clears it.

To keep only one of the two off, add it to `security.deny_tools`.

## Write tools
`evo.write.content.update|create|publish`, `evo.write.elements.save`, `evo.write.cache.clear`
plus the read tools `evo.elements.list|get`. Each one re-checks the manager permission of the
matching manager action (`save_document`, `publish_document`, `save_chunk`, `new_snippet`, ...),
document-group access, element locks, fires the same `OnBefore*FormSave`/`On*FormSave` events
and writes a `manager_log` row, so an admin sees API changes next to browser ones.

[![Creating and publishing a document](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-mcp/10-write-create-publish.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-mcp/10-write-create-publish.mp4)

[![Saving a chunk and clearing the cache](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-mcp/11-write-elements-cache.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-mcp/11-write-elements-cache.mp4)

## Tools from other extras
An extra contributes tools by implementing `EvolutionCMS\eMCP\Contracts\ToolProvider` and
registering it in its service provider's `boot()`:

```php
if (class_exists(\EvolutionCMS\eMCP\Services\ToolRegistry::class)) {
    app(\EvolutionCMS\eMCP\Services\ToolRegistry::class)->register(new MyToolProvider());
}
```

Tools are plain `Laravel\Mcp\Server\Tool` classes with a `#[Name('vendor.domain.action')]`.
Mark the ones that change the site with `EvolutionCMS\eMCP\Contracts\WritesSite` so
`security.enable_write_tools` and the `mcp:write` scope apply to them, the ones that delete data
with `DestructiveSite`, the ones that store server-side code with `ExecutesCode`, the ones that can
cost money with `SpendsMoney` (`security.enable_spend_tools`, `mcp:spend`), and declare a
required Evo permission with `RequiresPermission`. Tool code
runs as the impersonated manager, so `evo()->hasPermission()` and the extra's own guards behave as
on the page; `Support\ToolError` builds structured error results. Alternatively list classes under
`mcp.servers[].extra_tools`. Example: `elcreator/aimage` ships `aimage.*` tools this way. The full
contract (naming, identity rules, error format) is in [DOCS.md](../DOCS.md#701-extension-tool-contract).
