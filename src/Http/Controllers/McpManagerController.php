<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Http\Controllers;

use EvolutionCMS\eMCP\Support\ToolContract;

use EvolutionCMS\eMCP\Middleware\EnsureMcpScopes;
use EvolutionCMS\eMCP\Servers\CompactServer;
use EvolutionCMS\eMCP\Services\AuditLogger;
use EvolutionCMS\eMCP\Services\ExtrasAdmin;
use EvolutionCMS\eMCP\Services\ScopePolicy;
use EvolutionCMS\eMCP\Services\SecurityPolicy;
use EvolutionCMS\eMCP\Services\ServerRegistry;
use EvolutionCMS\eMCP\Services\ToolListNotifications;
use EvolutionCMS\eMCP\Services\ToolRegistry;
use EvolutionCMS\eMCP\Services\ToolsRevision;
use EvolutionCMS\eMCP\Support\JsonRpcPayload;
use EvolutionCMS\eMCP\Support\TraceContext;
use EvolutionCMS\eMCP\Support\TransportError;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Transport\HttpTransport;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class McpManagerController
{
    public function __construct(
        private readonly ServerRegistry $registry,
        private readonly SecurityPolicy $securityPolicy,
        private readonly AuditLogger $auditLogger
    ) {
    }

    public function __invoke(Request $request, string $server): Response
    {
        $startedAt = microtime(true);
        $auditMethod = $this->resolveAuditMethod($request);

        $validationError = $this->validateIncomingRequest($request, $server);
        if ($validationError !== null) {
            return $this->finalizeResponse($request, $validationError, $server, $auditMethod, $startedAt);
        }

        if (!$this->securityPolicy->isServerAllowed($server)) {
            return $this->finalizeResponse(
                $request,
                TransportError::response($request, 403, 'server_denied', 'Server denied by policy'),
                $server,
                $auditMethod,
                $startedAt
            );
        }

        $payload = $request->json()->all();
        if (is_array($payload)) {
            $toolName = $this->securityPolicy->resolveToolName($payload);
            $arguments = JsonRpcPayload::argumentsOf($payload);
            if ($toolName !== null && $this->securityPolicy->isToolDenied($server, $toolName, $arguments)) {
                return $this->finalizeResponse(
                    $request,
                    TransportError::response($request, 403, 'tool_denied', 'Tool denied by policy'),
                    $server,
                    $auditMethod,
                    $startedAt
                );
            }

            if ($toolName !== null && !$this->securityPolicy->isToolPermitted($toolName, $arguments)) {
                return $this->finalizeResponse(
                    $request,
                    TransportError::response($request, 403, 'permission_denied', 'Permission denied'),
                    $server,
                    $auditMethod,
                    $startedAt
                );
            }
        }

        $serverClass = $this->registry->resolveWebServerClassByHandle($server);
        if ($serverClass === null) {
            return $this->finalizeResponse(
                $request,
                TransportError::response($request, 404, 'server_not_found', 'Server not found'),
                $server,
                $auditMethod,
                $startedAt
            );
        }

        $notifications = null;
        $files = null;
        if (ToolListNotifications::handles($request, $auditMethod)) {
            try {
                $files = $auditMethod !== 'initialize' ? ToolsRevision::current() : null;
                $notifications = app(ToolListNotifications::class);
            } catch (\Throwable $e) {
                $this->logInternalError($request, $server, $auditMethod, $e);
            }
        }

        try {
            if (str_starts_with($auditMethod, 'admin/extras/') && ExtrasAdmin::handles($auditMethod)) {
                $response = app(ExtrasAdmin::class)->handle($request, $auditMethod);

                return $this->finalizeResponse($request, $response, $server, $auditMethod, $startedAt);
            }

            [$response, $mcpServer] = $this->runServer($request, $serverClass, $server);
            if ($mcpServer === null) {
                return $this->finalizeResponse($request, $response, $server, $auditMethod, $startedAt);
            }
        } catch (\Throwable $e) {
            $this->logInternalError($request, $server, $auditMethod, $e);

            if ((bool)config('app.debug', false)) {
                throw $e;
            }

            $errorMessage = 'Internal server error';
            if (app()->runningInConsole()) {
                $errorMessage = trim($e->getMessage()) !== '' ? $e->getMessage() : $errorMessage;
            }

            return $this->finalizeResponse(
                $request,
                TransportError::response($request, 500, 'internal_error', $errorMessage),
                $server,
                $auditMethod,
                $startedAt
            );
        }

        if (!$response instanceof StreamedResponse && $this->isInitializeRequest($request)) {
            $this->injectPlatformMetadata($request, $response, $server, $notifications);
        }

        if (!$response instanceof StreamedResponse && $this->isToolsListRequest($request)) {
            $this->injectToolAnnotations($response);
        }

        if ($response instanceof StreamedResponse) {
            $streamError = $this->enforceStreamingPolicy($request, $server, $response);
            if ($streamError !== null) {
                return $this->finalizeResponse($request, $streamError, $server, $auditMethod, $startedAt);
            }
        } else {
            $sizeError = $this->enforceResultSizeLimit($request, $server, $response);
            if ($sizeError !== null) {
                return $this->finalizeResponse($request, $sizeError, $server, $auditMethod, $startedAt);
            }
        }

        if ($notifications !== null && $files !== null) {
            try {
                $response = $notifications->apply($request, $server, $auditMethod, $response, $mcpServer, $files);
            } catch (\Throwable $e) {
                $this->logInternalError($request, $server, $auditMethod, $e);
            }
        }

        return $this->finalizeResponse($request, $response, $server, $auditMethod, $startedAt);
    }

    private function logInternalError(Request $request, string $server, string $method, \Throwable $e): void
    {
        try {
            $channel = trim((string)config('cms.settings.eMCP.logging.channel', 'emcp'));
            if ($channel === '') {
                $channel = 'emcp';
            }

            Log::channel($channel)->error('emcp.internal_error', [
                'server_handle' => $server,
                'method' => $method,
                'trace_id' => TraceContext::resolve($request),
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);
        } catch (\Throwable) {
            // Logging must not break request processing.
        }
    }

    /** @return array{Response, Server|null} no server when the call was refused */
    private function runServer(Request $request, string $serverClass, string $handle): array
    {
        // laravel/mcp 1.x is stateless: no session ID, every request stands alone.
        $transport = new HttpTransport($request);

        $server = app()->make($serverClass, ['transport' => $transport]);
        $server->start();
        if ($server instanceof CompactServer) {
            $server->open($handle, $request->attributes->get(JsonRpcPayload::GRANTED_SCOPES));
        }
        // After start(): boot() may add tools.
        $this->securityPolicy->restrictServer($server, $handle);
        $refusal = $this->refuseServedTool($request, $handle);
        if ($refusal !== null) {
            return [$refusal, null];
        }
        $response = $transport->run();
        if ($server instanceof CompactServer && $server->refusal() !== null) {
            $request->attributes->set('emcp.gateway.refused', $server->refusal());
        }

        // laravel/mcp 0.x issued this on initialize; clients send it back, and eMCP keys the per-client
        // tool catalog (ToolListNotifications) on it. Nothing is stored for it on the server.
        if ($this->isInitializeRequest($request) && $response->isSuccessful() && !$response->headers->has('MCP-Session-Id')) {
            $response->headers->set('MCP-Session-Id', bin2hex(random_bytes(16)));
        }

        return [$response, $server];
    }

    /** The policy again, now that the class behind the tool name is known: boot() may have added it. */
    private function refuseServedTool(Request $request, string $handle): ?Response
    {
        $toolName = $this->securityPolicy->resolveToolName((array)JsonRpcPayload::of($request));
        if ($toolName === null) {
            return null;
        }

        $arguments = JsonRpcPayload::toolArguments($request);
        if ($this->securityPolicy->isToolDenied($handle, $toolName, $arguments)) {
            return TransportError::response($request, 403, 'tool_denied', 'Tool denied by policy');
        }
        if (!$this->securityPolicy->isToolPermitted($toolName, $arguments)) {
            return TransportError::response($request, 403, 'permission_denied', 'Permission denied');
        }
        if ($request->attributes->get(JsonRpcPayload::GRANTED_SCOPES) === null) {
            return null;
        }
        $missing = (new ScopePolicy())->missingToolScopes($request, $toolName, $arguments);

        return $missing === [] ? null : EnsureMcpScopes::denied($request, $missing);
    }

    private function isInitializeRequest(Request $request): bool
    {
        $payload = $request->json()->all();

        return is_array($payload) && ($payload['method'] ?? null) === 'initialize';
    }

    private function isToolsListRequest(Request $request): bool
    {
        $payload = $request->json()->all();

        return is_array($payload) && ($payload['method'] ?? null) === 'tools/list';
    }

    /**
     * Fills readOnlyHint / destructiveHint from the WritesSite / DestructiveSite markers.
     * Hints a tool sets itself are kept.
     */
    private function injectToolAnnotations(Response $response): void
    {
        $raw = $response->getContent();
        if (!is_string($raw) || $raw === '') {
            return;
        }

        // Decoded as objects, so empty JSON objects ({} schemas, annotations) survive re-encoding.
        $payload = json_decode($raw);
        if (!is_object($payload) || !is_array($payload->result->tools ?? null)) {
            return;
        }

        $registry = app(ToolRegistry::class);
        $changed = false;
        foreach ($payload->result->tools as $tool) {
            if (!is_object($tool) || !is_string($tool->name ?? null)) {
                continue;
            }

            $hints = $registry->annotationsFor($tool->name);
            if ($hints === []) {
                continue;
            }

            $existing = is_object($tool->annotations ?? null) ? get_object_vars($tool->annotations) : [];
            $tool->annotations = (object)($existing + $hints);
            $changed = true;
        }

        if ($changed) {
            $response->setContent(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
    }

    private function injectPlatformMetadata(
        Request $request,
        Response $response,
        string $server,
        ?ToolListNotifications $notifications
    ): void {
        $raw = $response->getContent();
        if (!is_string($raw) || $raw === '') {
            return;
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload) || !isset($payload['result']) || !is_array($payload['result'])) {
            return;
        }

        $payload['result']['serverInfo']['platform'] = 'eMCP';
        $payload['result']['serverInfo']['platformVersion'] = $this->packageVersion();
        $payload['result']['capabilities']['evo']['toolsetVersion'] = ToolContract::VERSION;
        if ($notifications !== null) {
            try {
                if ($notifications->register($request, $server, $response, $payload['result'])) {
                    $payload['result']['capabilities']['tools']['listChanged'] = true;
                }
            } catch (\Throwable $e) {
                $this->logInternalError($request, $server, 'initialize', $e);
            }
        }
        // Which site this is and which domains the installation serves, so an agent told "put
        // it on site.com" can check rather than guess (one installation may serve several).
        $payload['result']['serverInfo']['site'] = \EvolutionCMS\eMCP\Support\SiteDomains::describe(
            function_exists('request') ? (string)request()->getHttpHost() : null
        );

        $response->setContent(json_encode($payload, JSON_UNESCAPED_SLASHES));
    }

    private function appendTraceHeader(Request $request, Response $response): void
    {
        $traceId = TraceContext::resolve($request);
        if ($traceId === '') {
            return;
        }

        $traceHeader = (string)config('cms.settings.eMCP.trace.header', 'X-Trace-Id');
        $response->headers->set($traceHeader, $traceId);
    }

    private function packageVersion(): string
    {
        if (class_exists(\Composer\InstalledVersions::class)) {
            try {
                $version = \Composer\InstalledVersions::getPrettyVersion('evolution-cms/emcp');
                if (is_string($version) && $version !== '') {
                    return $version;
                }
            } catch (\Throwable) {
                // fallback below
            }
        }

        return 'dev';
    }

    private function validateIncomingRequest(Request $request, string $server): ?Response
    {
        $contentType = strtolower(trim((string)$request->headers->get('Content-Type', '')));
        if ($contentType === '' || !str_starts_with($contentType, 'application/json')) {
            return TransportError::response($request, 415, 'unsupported_media_type', 'Unsupported media type');
        }

        $rawBody = $request->getContent();
        $maxPayloadBytes = $this->resolveMaxPayloadBytes($server);
        if (is_string($rawBody) && strlen($rawBody) > $maxPayloadBytes) {
            return TransportError::response($request, 413, 'payload_too_large', 'Payload too large');
        }

        return null;
    }

    private function enforceResultSizeLimit(Request $request, string $server, Response $response): ?Response
    {
        $content = $response->getContent();
        if (!is_string($content)) {
            return null;
        }

        $maxResultBytes = $this->resolveMaxResultBytes($server);
        if (strlen($content) > $maxResultBytes) {
            return TransportError::response($request, 413, 'result_too_large', 'Result too large');
        }

        return null;
    }

    private function enforceStreamingPolicy(Request $request, string $server, StreamedResponse $response): ?Response
    {
        if (!$this->resolveStreamEnabled($server)) {
            return TransportError::response($request, 403, 'streaming_disabled', 'Streaming is disabled');
        }

        $maxSeconds = $this->resolveStreamMaxSeconds($server);
        $heartbeatSeconds = $this->resolveHeartbeatSeconds($server);
        $abortOnDisconnect = $this->resolveAbortOnDisconnect($server);

        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache, no-transform');
        $response->headers->set('X-Accel-Buffering', 'no');
        $response->headers->set('X-eMCP-Stream-Max-Seconds', (string)$maxSeconds);
        $response->headers->set('X-eMCP-Heartbeat-Seconds', (string)$heartbeatSeconds);

        if (function_exists('set_time_limit') && $maxSeconds > 0) {
            @set_time_limit($maxSeconds + 5);
        }

        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(!$abortOnDisconnect);
        }

        return null;
    }

    private function resolveMaxPayloadBytes(string $server): int
    {
        $globalKb = max(1, (int)config('cms.settings.eMCP.limits.max_payload_kb', 256));
        $serverKb = $this->resolveServerNumeric('limits.max_payload_kb', $server);
        $effectiveKb = $serverKb !== null ? max(1, $serverKb) : $globalKb;

        return $effectiveKb * 1024;
    }

    private function resolveMaxResultBytes(string $server): int
    {
        $global = max(1, (int)config('cms.settings.eMCP.limits.max_result_bytes', 1048576));
        $serverOverride = $this->resolveServerNumeric('limits.max_result_bytes', $server);

        return $serverOverride !== null ? max(1, $serverOverride) : $global;
    }

    private function resolveStreamEnabled(string $server): bool
    {
        $global = (bool)config('cms.settings.eMCP.stream.enabled', false);
        $serverOverride = $this->resolveServerValue('stream.enabled', $server);
        if ($serverOverride === null) {
            return $global;
        }

        return (bool)$serverOverride;
    }

    private function resolveStreamMaxSeconds(string $server): int
    {
        $global = max(1, (int)config('cms.settings.eMCP.stream.max_stream_seconds', 120));
        $serverOverride = $this->resolveServerNumeric('stream.max_stream_seconds', $server);

        return $serverOverride !== null ? max(1, $serverOverride) : $global;
    }

    private function resolveHeartbeatSeconds(string $server): int
    {
        $global = max(1, (int)config('cms.settings.eMCP.stream.heartbeat_seconds', 15));
        $serverOverride = $this->resolveServerNumeric('stream.heartbeat_seconds', $server);

        return $serverOverride !== null ? max(1, $serverOverride) : $global;
    }

    private function resolveAbortOnDisconnect(string $server): bool
    {
        $global = (bool)config('cms.settings.eMCP.stream.abort_on_disconnect', true);
        $serverOverride = $this->resolveServerValue('stream.abort_on_disconnect', $server);
        if ($serverOverride === null) {
            return $global;
        }

        return (bool)$serverOverride;
    }

    private function resolveServerNumeric(string $key, string $server): ?int
    {
        $value = $this->resolveServerValue($key, $server);
        if (!is_numeric($value)) {
            return null;
        }

        return (int)$value;
    }

    private function resolveServerValue(string $key, string $server): mixed
    {
        $serverConfig = $this->resolveServerConfig($server);
        if ($serverConfig === []) {
            return null;
        }

        return data_get($serverConfig, $key);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveServerConfig(string $server): array
    {
        $servers = config('mcp.servers', []);
        if (!is_array($servers)) {
            return [];
        }

        foreach ($servers as $item) {
            if (!is_array($item)) {
                continue;
            }

            if (trim((string)($item['handle'] ?? '')) !== $server) {
                continue;
            }

            return $item;
        }

        return [];
    }

    /**
     * Calls to destructive tools and calls that store backend code or can cost money are marked so
     * they can be found in the audit log. A compact call is always recorded with the tool inside.
     *
     * @return array<string, mixed>
     */
    private function auditExtra(Request $request): array
    {
        $payload = $request->json()->all();
        $toolName = is_array($payload) ? $this->securityPolicy->resolveToolName($payload) : null;
        if ($toolName === null) {
            return [];
        }
        $gateway = JsonRpcPayload::gateway($request);

        $registry = app(ToolRegistry::class);
        $extra = [];
        if ($registry->isDestructiveTool($toolName)) {
            $extra['destructive'] = true;
            $extra['reversible'] = $registry->isReversible($toolName);
        }
        if ($registry->writesCode($toolName, JsonRpcPayload::argumentsOf($payload))) {
            $extra['executes_code'] = true;
        }
        if ($registry->spendsMoney($toolName, JsonRpcPayload::argumentsOf($payload))) {
            $extra['spends_money'] = true;
        }
        if ($gateway !== null) {
            $extra['gateway'] = $gateway;
            $refused = $request->attributes->get('emcp.gateway.refused');
            if ($refused !== null) {
                $extra['refused'] = $refused;
            }
        }

        return $extra === [] ? [] : ['source' => 'mcp', 'tool' => $toolName] + $extra;
    }

    private function resolveAuditMethod(Request $request): string
    {
        $payload = $request->json()->all();
        if (!is_array($payload)) {
            return 'unknown';
        }

        $method = trim((string)($payload['method'] ?? ''));

        return $method !== '' ? $method : 'unknown';
    }

    private function finalizeResponse(Request $request, Response $response, string $server, string $method, float $startedAt): Response
    {
        $this->appendTraceHeader($request, $response);

        $this->auditLogger->log(
            $request,
            $server,
            $method,
            $response->getStatusCode(),
            $startedAt,
            null,
            $this->auditExtra($request)
        );

        return $response;
    }
}
