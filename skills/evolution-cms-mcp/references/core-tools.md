# eMCP core tools

Canonical contract: `TOOLSET.md` in the eMCP package (toolset version 2.0).
All tools are called with MCP `tools/call`: `{"name": "<tool>", "arguments": {...}}`.

## Contents

- [Content reads](#content-reads)
- [Search filters](#search-filters)
- [Content writes](#content-writes)
- [Elements](#elements)
- [Models](#models)
- [Responses](#responses)
- [Errors](#errors)

## Content reads

All return non-deleted documents the acting user may see (document groups apply).

| Tool | Required | Optional |
|---|---|---|
| `evo.content.get` | `id` | `with_tvs` |
| `evo.content.tree` | `id`, `limit` | `depth`, `offset`, `with_tvs`, `menuindex_from`, `menuindex_to` |
| `evo.content.ancestors` | `id` | `depth`, `with_tvs` |
| `evo.content.siblings` | `id`, `limit` (except `adjacent`) | `direction`, `offset`, `with_tvs`, `menuindex_from`, `menuindex_to` |
| `evo.content.search` | `limit` | see below |

List items carry `id, parent, pagetitle, longtitle, description, alias, published, deleted,
hidemenu, menuindex, template, createdon, editedon, pub_date, unpub_date, isfolder, type` and the TVs
asked for. `evo.content.get` adds `menutitle, introtext, content, link_attributes, searchable,
cacheable, richtext, contentType, editedby, createdby, publishedon`.

`with_tvs`: TV names, `"price"` for the stored value or `"price:d"` to fall back to the TV
default when a document has no value.

Ranges use inclusive `menuindex_from` and `menuindex_to` on `tree` at depth 1 or `siblings` in the `all` direction.

## Search filters

`evo.content.search` arguments:

- `parent` (int) with `depth` (int, max 6): restrict to a subtree.
- `published`, `deleted`, `hidemenu` (bool), `template` (int).
- `with_tvs` (string[]).
- `tv_filters`: `[{"tv": "price", "op": ">", "value": "100", "cast": "UNSIGNED", "use_default": false}]`.
- `tv_order`: `[{"tv": "price", "dir": "asc", "cast": "UNSIGNED"}]`.
- `tags_data`: `{"tv_id": 17, "tags": ["red", "sale"]}`.
- `order_by`: `id | pagetitle | menuindex | createdon | pub_date`; `order_dir`: `asc | desc`;
  `order_by_date`: `asc | desc`.
- `limit` (required), `offset`.

Operators: `=`, `!=`, `>`, `>=`, `<`, `<=`, `in`, `not_in`, `like`, `like-l`, `like-r`, `null`,
`!null`. Casts: `UNSIGNED`, `SIGNED`, `DECIMAL(p,s)`. Raw TV filter strings are rejected.

## Content writes

Need `enable_write_tools` and the `mcp:write` scope. Each re-checks the matching manager
permission and document-group access and writes a manager log row ("... via MCP"). Document
writes do not fire `OnDocFormSave`, so plugins hooked there (search index, sitemap, SEO extras) do
not run; re-save in the manager or clear the cache when those matter.

| Tool | Arguments | Permission |
|---|---|---|
| `evo.write.content.create` | `parent` (0 = root), `fields` (needs `pagetitle`), `tvs` | `new_document`; `publish_document` to create published |
| `evo.write.content.update` | `id`, `fields`, `tvs` | `save_document`; publish changes need `publish_document` |
| `evo.write.content.publish` | `id`, `action`: `publish`, `unpublish`, `delete`, `undelete` | `publish_document` or `delete_document` |
| `evo.write.cache.clear` | none | `empty_cache` |

Writable `fields`: `pagetitle, longtitle, description, alias, introtext, content, menutitle,
template, parent, published, pub_date, unpub_date, hidemenu, menuindex, isfolder, searchable,
cacheable, richtext, type, contentType, content_dispo, link_attributes, alias_visible,
hide_from_tree, show_in_search`. `tvs` is an object keyed by TV name.

A value starting with `@EVAL` or `@SELECT` (also behind `@INHERIT`) counts as code and needs the
code gate.

## Elements

`type` is one of `template`, `tv`, `chunk`, `snippet`, `plugin`.

| Tool | Arguments | Notes |
|---|---|---|
| `evo.elements.list` | `type`, `search`, `category`, `limit` (default 50, max 200), `offset` | No code; includes `locked_by` |
| `evo.elements.get` | `type`, `id` or exact `name` | Includes code |
| `evo.write.elements.save` | `type`, `id` (omit to create), `fields` | `new_*` / `save_*` permission; refuses locked elements; fires `OnBefore*FormSave` / `On*FormSave` |

Code field per type: `content` (template), `default_text` (tv), `snippet` (chunk and snippet),
`plugincode` (plugin). Saving a snippet or plugin, or a TV with a code binding in `elements`,
`default_text` or `display_params`, needs the code gate (`enable_code_tools`, `mcp:code`).

## Models

`evo.model.list`: `model`, `limit` (required), `offset`, `order_by`, `order_dir`, `filters`:

```json
{"model": "User", "limit": 20,
 "filters": {"where": [{"field": "username", "op": "like", "value": "hanna"}]}}
```

`evo.model.get`: `model`, `id`. Only allowlisted fields are returned; `password`, `cachepwd`,
`verified_key`, `refresh_token`, `access_token` and `sessionid` are never included.

## Logs and settings

Both need the site switch `enable_system_tools`.

| Tool | Arguments | Permission |
|---|---|---|
| `evo.logs` | `type`: `manager` or `events`; `id`, `user`, `search`, `from`, `to`, `limit` (default 20, max 100), `offset`; `action` (manager), `level`: `info`, `warning`, `error`, `mail` (events) | `logs` for `manager`, `view_eventlog` for `events` |
| `evo.settings` | none, or `names` for full values; `set`: `{"site_name": "Acme"}` to change | `settings`; `set` also needs `enable_write_tools` and `mcp:write` |

An event in a list carries an excerpt; read it with `id` when `text_truncated` is true. `search` reads the latest
2000 entries: when `meta.truncated` is true, narrow `from` and `to`. Settings that read with
`writable: false` can be changed only in the manager; `readable: false` means the value is not open to
agents, not that it is empty. `set` returns the previous values:
keep them to undo.

`pub_date` and `unpub_date` take ISO 8601 (`2027-01-31T09:00` is in the site timezone) or 0 to clear.
A future `pub_date` hides the document until then. Reads return the stored integers;
`evo.content.search` with `scheduled: true` adds `publish_at` and `unpublish_at` in ISO 8601.

## Responses

```json
{"items": [], "meta": {"limit": 20, "offset": 0, "count": 0, "toolsetVersion": "2.0"}}
```

Get-like tools return `item` (null when not found or not visible).

## Errors

| Kind | Shape |
|---|---|
| Invalid arguments, missing permission, locked element | JSON-RPC `-32602` with a field message |
| Unknown tool or model | JSON-RPC `-32601` |
| Auth, scope, policy | HTTP `401` / `403` with `error` code |
| Duplicate `Idempotency-Key` with another payload | HTTP `409` |
| Too large | HTTP `413` (`payload_too_large`, `result_too_large`) |
| Too many requests | HTTP `429` (`rate_limited`) |
