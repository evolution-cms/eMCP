<?php

return [
    'enable' => true,

    'mode' => [
        'internal' => true,
        'api' => true,
    ],

    'route' => [
        'manager_prefix' => 'emcp',
        'api_prefix' => 'mcp',
    ],

    'auth' => [
        // pat      - personal access tokens issued in the manager / by artisan (no extra packages)
        // sapi_jwt - JWT issued by seiger/sapi
        // none     - no API authentication (development only)
        // In every mode the request runs as the authenticated manager user, with that user's permissions.
        'mode' => 'pat',
        'require_scopes' => true,
        // Optional eOpenAuthServer integration. OAuth clients get the same scopes as tokens, and the
        // security.enable_* switches below apply to both.
        'oauth' => ['enabled' => true],
        // Keep the standard names of the four scopes below for emcp_ tokens and OAuth: neither can
        // be granted a renamed scope, so only sapi_jwt tokens can carry one.
        // Extra scope a token needs to call evo.write.* tools.
        'write_scope' => 'mcp:write',
        // Extra scope (on top of write_scope) a token needs to call DestructiveSite tools.
        'destructive_scope' => 'mcp:destructive',
        // Extra scope (on top of write_scope) a token needs to store backend code: snippets,
        // plugins, @EVAL/@SELECT/@INCLUDE bindings, ExecutesCode tools.
        'code_scope' => 'mcp:code',
        // Extra scope a token needs to call tools that can cost money (SpendsMoney). It must be named:
        // no other scope includes it, not even the `*` of a JWT.
        'spend_scope' => 'mcp:spend',
        'scope_map' => [
            'mcp:read' => [
                'initialize',
                'ping',
                'tools/list',
                'resources/list',
                'resources/read',
                'prompts/list',
                'prompts/get',
                'completion/complete',
                'resources/templates/list',
                // JSON-RPC notifications (notifications/initialized, notifications/cancelled, ...)
                'notifications/*',
            ],
            'mcp:call' => ['tools/call'],
            'mcp:admin' => ['admin/*'],
        ],
    ],

    'tokens' => [
        // Manager page where a user creates their own tokens: {manager_url}/{manager_prefix}/tokens
        'self_service' => true,
    ],

    'acl' => [
        'permission' => 'emcp',
    ],

    'queue' => [
        'driver' => 'stask',
        'failover' => 'sync',
    ],

    'rate_limit' => [
        'enabled' => true,
        'per_minute' => 60,
    ],

    'limits' => [
        'max_payload_kb' => 256,
        'max_result_items' => 100,
        'max_result_bytes' => 1048576,
    ],

    'stream' => [
        'enabled' => false,
        'max_stream_seconds' => 120,
        'heartbeat_seconds' => 15,
        'abort_on_disconnect' => true,
    ],

    'tool_catalog' => [
        'notify_changes' => true,
    ],

    'logging' => [
        'channel' => 'emcp',
        'audit_enabled' => true,
        'redact_keys' => [
            'authorization',
            'token',
            'jwt',
            'secret',
            'cookie',
            'password',
            'api_key',
        ],
    ],

    'security' => [
        'allow_servers' => ['*'],
        'deny_tools' => [],
        // evo.logs and evo.settings. Off: they are hidden and refused, also for tokens issued before.
        'enable_system_tools' => false,
        'enable_write_tools' => false,
        // Tools that delete data (DestructiveSite). Off: they are hidden and refused.
        'enable_destructive_tools' => false,
        // Writing code the server executes (PHP, code bindings). Off: refused, even for admins.
        'enable_code_tools' => false,
        // Tools that can cost money: paid API credits, generation, refunds (SpendsMoney). Off: they are
        // hidden and refused.
        'enable_spend_tools' => false,
        // Installing and uninstalling Extras over the API (admin/extras/*). Off: both are refused.
        // Install also needs enable_write_tools, uninstall also enable_destructive_tools.
        'enable_extras_mutations' => false,
    ],

    'actor' => [
        'mode' => 'initiator',
        'service_username' => 'MCP',
        'service_role' => 'MCP',
        'block_login' => true,
    ],

    'trace' => [
        'header' => 'X-Trace-Id',
        'generate_if_missing' => true,
    ],

    'idempotency' => [
        'header' => 'Idempotency-Key',
        'ttl_seconds' => 86400,
        'storage' => 'stask_meta',
    ],

    'domain' => [
        'content' => [
            'max_depth' => 6,
            'max_limit' => 100,
            'max_offset' => 5000,
        ],
        'settings' => [
            // Settings evo.settings may write besides its own list: names or patterns, e.g. 'client_*'.
            // Security, code, file, mail and secret settings are refused even when listed here.
            'writable' => [],
            // Settings whose values evo.settings may show besides its own list; of any other it tells
            // only the name. The writable ones are readable too. Secret names are never shown.
            'readable' => [],
        ],
        'models' => [
            'max_offset' => 5000,
            'allow' => [
                'SiteTemplate',
                'SiteTmplvar',
                'SiteTmplvarContentvalue',
                'SiteSnippet',
                'SitePlugin',
                'SiteModule',
                'Category',
                'User',
                'UserAttribute',
                'UserRole',
                'Permissions',
                'PermissionsGroups',
                'RolePermissions',
            ],
        ],
    ],
];
