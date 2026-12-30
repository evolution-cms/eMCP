<?php

declare(strict_types=1);

namespace Illuminate\Http {
    class Request
    {
        public Attributes $attributes;

        public function __construct(private array $body, array $attributes)
        {
            $this->attributes = new Attributes($attributes);
        }

        public function getContent(): string
        {
            return json_encode($this->body, JSON_THROW_ON_ERROR);
        }
    }

    class Attributes extends \ArrayObject
    {
        public function get(string $key, mixed $default = null): mixed
        {
            return $this[$key] ?? $default;
        }

        public function set(string $key, mixed $value): void
        {
            $this[$key] = $value;
        }
    }

    class JsonResponse
    {
        public function __construct(public array $body, public int $status)
        {
        }

    }
}

namespace EvolutionCMS\eMCP\Support {
    class TraceContext
    {
        public static function resolve(): string
        {
            return '';
        }
    }
}

namespace Illuminate\Support {
    class Str
    {
        public static function isUuid(string $uuid): bool
        {
            return $uuid === '2c1e39b5-b745-4a60-bced-c200c8b3cfa3';
        }
    }
}

namespace EvolutionCMS\Services\Store {
    class CatalogService
    {
        public function getConsoleCatalog(): array
        {
            return [[
                'id' => 'console-extra',
                'composer_name' => 'example/extra',
                'version' => '1.0.0',
                'url' => ['fieldValue' => [['file' => '1.0.0']]],
                'current_version' => '0.9.0',
                'is_installed' => true,
            ]];
        }
    }

    class StoreContextService
    {
        public array $permissions = ['exec_module' => true, 'system_tasks.manage_packages' => true, 'system_tasks.view' => true];

        public function buildRequesterSnapshot(): array
        {
            return ['user_id' => 42, 'permissions' => $this->permissions];
        }

        public function isSuperAdmin(): bool
        {
            return false;
        }
    }
}

namespace EvolutionCMS\Services\SystemTasks {
    class SystemTaskService
    {
        public ?array $installRequest = null;
        public ?array $failure = null;
        public string $type = 'console_install';

        public function createTaskFromStoreRequest(string $type, array $params, array $requester, bool $isSuperAdmin): array
        {
            $this->installRequest = [$type, $params, $requester['user_id'], $isSuperAdmin];

            return $this->failure ?? $this->getTaskResultPayload(0, '2c1e39b5-b745-4a60-bced-c200c8b3cfa3', $requester, $isSuperAdmin);
        }

        public function getTaskResultPayload(int $id, string $uuid, array $requester, bool $isSuperAdmin): array
        {
            return ['ok' => true, 'task' => [
                'uuid' => $uuid,
                'type' => $this->type,
                'target' => 'example/extra',
                'requested_version' => '1.0.0',
                'status' => 'queued',
                'step' => 'queued',
                'progress' => 0,
                'error_code' => '',
                'message' => 'Queued',
                'logs' => [[
                    'seq' => 1,
                    'level' => 'error',
                    'step' => 'install_require',
                    'message' => 'Composer failed: https://user:pass@example.com/extra?token=secret',
                    'created_at' => null,
                    'context_json' => ['output' => 'Internal worker output'],
                ]],
            ]];
        }
    }
}

namespace {
    use EvolutionCMS\eMCP\Services\ExtrasAdmin;
    use EvolutionCMS\eMCP\Services\ScopePolicy;
    use EvolutionCMS\eMCP\Services\SecurityPolicy;
    use EvolutionCMS\Services\Store\CatalogService;
    use EvolutionCMS\Services\Store\StoreContextService;
    use EvolutionCMS\Services\SystemTasks\SystemTaskService;
    use Illuminate\Http\JsonResponse;
    use Illuminate\Http\Request;

    require_once __DIR__ . '/../../src/Support/GatewayCall.php';
    require_once __DIR__ . '/../../src/Support/JsonRpcPayload.php';
    require_once __DIR__ . '/../../src/Support/TransportError.php';
    require_once __DIR__ . '/../../src/Services/ScopePolicy.php';
    require_once __DIR__ . '/../../src/Services/SecurityPolicy.php';
    require_once __DIR__ . '/../../src/Support/SecretText.php';
    require_once __DIR__ . '/../../src/Services/ExtrasAdmin.php';

    $config = [];

    function config(string $key, mixed $default = null): mixed
    {
        return $GLOBALS['config'][$key] ?? $default;
    }

    function allowMutations(bool $extras = true, bool $write = true, bool $destructive = true): void
    {
        $GLOBALS['config'] = [
            'cms.settings.eMCP.security.enable_extras_mutations' => $extras,
            'cms.settings.eMCP.security.enable_write_tools' => $write,
            'cms.settings.eMCP.security.enable_destructive_tools' => $destructive,
        ];
    }

    function app(string $class): object
    {
        return $GLOBALS['services'][$class];
    }

    function assertSame(mixed $expected, mixed $actual, string $message): void
    {
        if ($actual !== $expected) {
            throw new RuntimeException($message . ' (got ' . var_export($actual, true) . ')');
        }
    }

    function callExtras(string $method, array $params = [], array $attributes = [], ?int $id = 1): JsonResponse
    {
        $method = 'admin/extras/' . $method;
        $request = new Request(
            ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params, 'id' => $id],
            $attributes + ['emcp.auth.user_id' => 42, 'emcp.auth.scopes' => ['mcp:admin', 'mcp:write', 'mcp:destructive']],
        );

        return (new ExtrasAdmin(new ScopePolicy(), new SecurityPolicy()))->handle($request, $method);
    }

    $context = new StoreContextService();
    $tasks = new SystemTaskService();
    $services = [CatalogService::class => new CatalogService(), StoreContextService::class => $context, SystemTaskService::class => $tasks];
    define('EVO_CORE_PATH', sys_get_temp_dir() . '/emcp-extras-' . bin2hex(random_bytes(6)) . '/');
    mkdir(EVO_CORE_PATH . 'storage', recursive: true);
    register_shutdown_function(static function (): void {
        $lockPath = EVO_CORE_PATH . 'storage/emcp-extras.lock';
        if (is_file($lockPath)) {
            unlink($lockPath);
        }
        rmdir(EVO_CORE_PATH . 'storage');
        rmdir(EVO_CORE_PATH);
    });
    $params = ['package' => 'example/extra'];
    $lookup = ['uuid' => '2c1e39b5-b745-4a60-bced-c200c8b3cfa3'];

    // Mutations are off until the site opts in, and then follow the write and destructive policies.
    $refused = callExtras('install', $params + ['version' => '1.0.0']);
    assertSame(403, $refused->status, 'Install is disabled by default');
    assertSame('extras_mutations_disabled', $refused->body['error']['code'], 'The refusal names the policy');
    assertSame(403, callExtras('uninstall', $params)->status, 'Uninstall is disabled by default');
    allowMutations(write: false);
    assertSame(403, callExtras('install', $params)->status, 'Install follows the write policy');
    allowMutations(destructive: false);
    assertSame(403, callExtras('uninstall', $params)->status, 'Uninstall follows the destructive policy');
    allowMutations(extras: false);
    assertSame(403, callExtras('install', $params)->status, 'Write tools alone do not enable install');
    assertSame(403, callExtras('uninstall', $params)->status, 'Write and destructive tools alone do not enable uninstall');
    assertSame(null, $tasks->installRequest, 'No task is enqueued while mutations are disabled');
    assertSame(200, callExtras('list')->status, 'List works with mutations disabled');
    assertSame(200, callExtras('status', $lookup)->status, 'Status works with mutations disabled');
    $context->permissions['system_tasks.manage_packages'] = false;
    assertSame(403, callExtras('list')->status, 'List keeps its package permission');
    $context->permissions['system_tasks.manage_packages'] = true;
    $context->permissions['system_tasks.view'] = false;
    assertSame(403, callExtras('status', $lookup)->status, 'Status keeps its view permission');
    $context->permissions['system_tasks.view'] = true;
    assertSame(403, callExtras('list', attributes: ['emcp.auth.scopes' => ['mcp:read']])->status, 'List keeps its admin scope');

    allowMutations(destructive: false);
    assertSame(403, callExtras('install', $params, ['emcp.auth.scopes' => ['mcp:admin']])->status, 'Install needs the write scope');
    assertSame(403, callExtras('uninstall', $params, ['emcp.auth.scopes' => ['mcp:admin', 'mcp:write']])->status, 'Uninstall needs the destructive scope');
    assertSame(null, $tasks->installRequest, 'Refused scopes enqueue nothing');
    allowMutations();
    assertSame(403, callExtras('install', $params, ['emcp.auth.scopes' => ['mcp:call']])->status, 'Admin scope is mandatory');
    assertSame(403, callExtras('install', $params, ['emcp.auth.user_id' => null])->status, 'API identity is mandatory');
    assertSame(403, callExtras('install', $params, ['emcp.auth.user_id' => 43])->status, 'Requester must be the API actor');
    assertSame(400, callExtras('install', $params, id: null)->status, 'An install notification must not enqueue work');
    $context->permissions['system_tasks.manage_packages'] = false;
    assertSame(403, callExtras('install', $params)->status, 'Native package permission is mandatory');
    $context->permissions['system_tasks.manage_packages'] = true;
    assertSame(400, callExtras('install', ['package' => 'unknown/extra'])->status, 'Only catalog packages may be installed');
    assertSame(400, callExtras('install', $params + ['version' => '2.0.0'])->status, 'An unknown version must not silently fall back');
    assertSame(null, $tasks->installRequest, 'Rejected requests must not enqueue work');
    assertSame('0.9.0', callExtras('list')->body['result']['packages'][0]['installed_version'], 'Catalog must expose the installed version');

    $accepted = callExtras('install', $params + ['version' => '1.0.0']);
    assertSame(202, $accepted->status, 'Installation is accepted asynchronously');
    assertSame(['console_install', ['catalog_item_id' => 'console-extra', 'version' => '1.0.0'], 42, false], $tasks->installRequest, 'Install must use the native queue as the requester');
    assertSame(false, isset($accepted->body['result']['logs']), 'Worker logs must stay out of the API result');
    assertSame($lookup['uuid'], $accepted->body['result']['uuid'], 'Install returns the task UUID');
    $status = callExtras('status', $lookup)->body['result'];
    assertSame('queued', $status['status'], 'Status must use the installation UUID');
    assertSame('Composer failed: https://[redacted]@example.com/extra?token=[redacted]', $status['logs'][0]['message'], 'Status must return Composer diagnostics with credentials masked');
    assertSame(false, isset($status['logs'][0]['context_json']), 'Status must omit internal worker context');
    $lock = fopen(EVO_CORE_PATH . 'storage/emcp-extras.lock', 'c');
    assertSame(true, flock($lock, LOCK_EX | LOCK_NB), 'The test must hold the site lock');
    assertSame(409, callExtras('install', $params)->status, 'Install must honor the site lock');
    assertSame(409, callExtras('uninstall', $params)->status, 'Uninstall must honor the same site lock');
    fclose($lock);
    $tasks->type = 'console_uninstall';
    assertSame(202, callExtras('uninstall', $params)->status, 'Uninstallation is accepted asynchronously');
    assertSame(['console_uninstall', ['catalog_item_id' => 'console-extra', 'version' => ''], 42, false], $tasks->installRequest, 'Uninstall must use the native queue');
    assertSame('console_uninstall', callExtras('status', $lookup)->body['result']['type'], 'Status must also track uninstall tasks');
    assertSame(400, callExtras('uninstall', $params + ['version' => '1.0.0'])->status, 'Uninstall must target the installed version');
    $tasks->type = 'site_update';
    assertSame(404, callExtras('status', $lookup)->status, 'Unrelated system tasks must stay out of the API');
    $tasks->failure = ['ok' => false, 'error_code' => 'GLOBAL_LOCK_ACTIVE', 'message' => 'Another task is active'];
    assertSame(409, callExtras('install', $params)->status, 'Concurrent mutations must preserve the native lock conflict');
    assertSame('', $tasks->installRequest[1]['version'], 'Omitted version must use Evo’s catalog default');

    echo "ExtrasAdminTest passed\n";
}
