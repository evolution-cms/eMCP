<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Services;

use EvolutionCMS\eMCP\Support\JsonRpcPayload;
use EvolutionCMS\eMCP\Support\SecretText;
use EvolutionCMS\eMCP\Support\TransportError;
use EvolutionCMS\Services\Store\CatalogService;
use EvolutionCMS\Services\Store\StoreContextService;
use EvolutionCMS\Services\SystemTasks\SystemTaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class ExtrasAdmin
{
    private const LIST = 'admin/extras/list';
    private const INSTALL = 'admin/extras/install';
    private const UNINSTALL = 'admin/extras/uninstall';
    private const STATUS = 'admin/extras/status';
    private const INSTALL_TASK = 'console_install';
    private const UNINSTALL_TASK = 'console_uninstall';

    public function __construct(
        private readonly ScopePolicy $scopePolicy,
        private readonly SecurityPolicy $securityPolicy,
    ) {
    }

    public static function handles(string $method): bool
    {
        return in_array($method, [self::LIST, self::INSTALL, self::UNINSTALL, self::STATUS], true);
    }

    public function handle(Request $request, string $method): JsonResponse
    {
        $operation = substr($method, strlen('admin/extras/'));
        $scopes = $this->scopePolicy->resolveExtrasScopes($operation);
        $missing = array_values(array_filter($scopes, fn(string $scope): bool => !$this->scopePolicy->requestHasScope($request, $scope)));
        if ((int)$request->attributes->get('emcp.auth.user_id') <= 0 || $missing !== []) {
            $headers = $request->attributes->get('emcp.auth.mode') === 'oauth' ? OAuthBridge::insufficientScope($request, $missing) : [];

            return TransportError::response($request, 403, 'scope_denied', 'An API token with these scopes is required: ' . implode(', ', $scopes), $headers);
        }

        if (in_array($method, [self::INSTALL, self::UNINSTALL], true)
            && $this->securityPolicy->isExtrasMutationDenied($operation)) {
            return TransportError::response($request, 403, 'extras_mutations_disabled', 'Installing and uninstalling Extras over the API is disabled on this site');
        }

        $payload = JsonRpcPayload::of($request) ?? [];
        $id = $payload['id'] ?? null;
        if (($payload['jsonrpc'] ?? null) !== '2.0' || ($payload['method'] ?? null) !== $method
            || (!is_string($id) && !is_int($id))) {
            return $this->error(null, -32600, 'A JSON-RPC 2.0 request with an ID is required', 400);
        }

        $params = $payload['params'] ?? [];
        if (!is_array($params)) {
            return $this->error($id, -32602, 'Invalid params', 400);
        }

        if (!class_exists(SystemTaskService::class) || !class_exists(StoreContextService::class)
            || !class_exists(CatalogService::class)) {
            return $this->error($id, -32000, 'This Evo version does not provide the Extras task queue', 501);
        }

        $context = app(StoreContextService::class);
        $requester = $context->buildRequesterSnapshot();
        $permission = $method === self::STATUS ? 'system_tasks.view' : 'system_tasks.manage_packages';
        if ($requester['user_id'] !== (int)$request->attributes->get('emcp.auth.user_id')
            || empty($requester['permissions']['exec_module']) || empty($requester['permissions'][$permission])) {
            return TransportError::response($request, 403, 'permission_denied', 'Permission denied');
        }

        return match ($method) {
            self::LIST => $this->result($id, ['packages' => array_values($this->packages())]),
            self::INSTALL, self::UNINSTALL => $this->mutate($id, $method, $params, $requester, $context->isSuperAdmin()),
            self::STATUS => $this->status($id, $params, $requester, $context->isSuperAdmin()),
        };
    }

    private function mutate(int|string $id, string $method, array $params, array $requester, bool $isSuperAdmin): JsonResponse
    {
        $name = $params['package'] ?? null;
        $version = $params['version'] ?? '';
        if (!is_string($name) || !preg_match('~^[a-z0-9][a-z0-9_.-]*/[a-z0-9][a-z0-9_.-]*$~D', $name)
            || !is_string($version)) {
            return $this->error($id, -32602, 'Expected a Composer package name and an optional catalog version', 400);
        }

        $package = $this->packages()[$name] ?? null;
        if ($package === null || ($version !== '' && !in_array($version, $package['versions'], true))) {
            return $this->error($id, -32602, 'Package or version is missing from the Evo Extras catalog', 400);
        }

        $type = $method === self::INSTALL ? self::INSTALL_TASK : self::UNINSTALL_TASK;
        if ($type === self::UNINSTALL_TASK && ($version !== '' || !$package['installed'])) {
            return $this->error($id, -32602, 'Uninstall requires the name of an installed Extra', 400);
        }

        $lock = @fopen(EVO_CORE_PATH . 'storage/emcp-extras.lock', 'c');
        if ($lock === false) {
            return $this->error($id, -32000, 'Unable to open the Extras task lock', 503, 'EXTRAS_LOCK_UNAVAILABLE');
        }

        // Evo checks for active tasks and inserts the new task in separate operations.
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
                return $wouldBlock
                    ? $this->error($id, -32000, 'Another Extras request is queueing a task', 409, 'GLOBAL_LOCK_ACTIVE')
                    : $this->error($id, -32000, 'Unable to acquire the Extras task lock', 503, 'EXTRAS_LOCK_UNAVAILABLE');
            }

            $result = app(SystemTaskService::class)->createTaskFromStoreRequest($type, [
                'catalog_item_id' => $package['catalog_id'],
                'version' => $version,
            ], $requester, $isSuperAdmin);
        } finally {
            fclose($lock);
        }

        if (empty($result['ok'])) {
            $code = $result['error_code'] ?? 'TASK_CREATE_FAILED';
            $status = match ($code) {
                'ACL_DENIED' => 403,
                'GLOBAL_LOCK_ACTIVE' => 409,
                'SNAPSHOT_INVALID' => 400,
                default => 503,
            };

            return $this->error($id, -32000, $result['message'] ?? 'Unable to queue the Extras task', $status, $code);
        }

        return $this->result($id, $this->task($result['task']), 202);
    }

    private function status(int|string $id, array $params, array $requester, bool $isSuperAdmin): JsonResponse
    {
        $uuid = $params['uuid'] ?? null;
        if (!is_string($uuid) || !Str::isUuid($uuid)) {
            return $this->error($id, -32602, 'Expected the Extras task UUID', 400);
        }

        $result = app(SystemTaskService::class)->getTaskResultPayload(0, $uuid, $requester, $isSuperAdmin);
        if (empty($result['ok']) || !in_array($result['task']['type'] ?? null, [self::INSTALL_TASK, self::UNINSTALL_TASK], true)) {
            return $this->error($id, -32000, 'Extras task not found', 404);
        }

        $task = $result['task'];
        $logs = array_slice($task['logs'] ?? [], -30);

        return $this->result($id, $this->task($task) + [
            'message' => $this->logMessage($task['message']),
            'logs' => array_map(fn(array $entry): array => [
                'seq' => $entry['seq'],
                'level' => $entry['level'],
                'step' => $entry['step'],
                'message' => $this->logMessage($entry['message']),
                'created_at' => $entry['created_at'],
            ], $logs),
        ]);
    }

    private function logMessage(string $message): string
    {
        $message = SecretText::mask($message);

        return mb_strlen($message) > 4000 ? '…' . mb_substr($message, -4000) : $message;
    }

    private function packages(): array
    {
        $packages = [];
        foreach (app(CatalogService::class)->getConsoleCatalog() as $item) {
            $packages[$item['composer_name']] = [
                'package' => $item['composer_name'],
                'catalog_id' => $item['id'],
                'version' => $item['version'],
                'versions' => array_column($item['url']['fieldValue'], 'file'),
                'installed' => !empty($item['is_installed']),
                'installed_version' => $item['current_version'] ?? '',
            ];
        }

        return $packages;
    }

    private function task(array $task): array
    {
        return [
            'uuid' => $task['uuid'],
            'type' => $task['type'],
            'package' => $task['target'],
            'version' => $task['requested_version'],
            'status' => $task['status'],
            'step' => $task['step'],
            'progress' => $task['progress'],
            'error_code' => $task['error_code'],
        ];
    }

    private function result(int|string $id, array $result, int $status = 200): JsonResponse
    {
        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], $status);
    }

    private function error(int|string|null $id, int $code, string $message, int $status, ?string $reason = null): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];
        if ($reason !== null) {
            $error['data'] = ['reason' => $reason];
        }

        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'error' => $error], $status);
    }
}
