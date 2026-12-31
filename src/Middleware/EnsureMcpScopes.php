<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Middleware;

use Closure;
use EvolutionCMS\eMCP\Services\ExtrasAdmin;
use EvolutionCMS\eMCP\Services\OAuthBridge;
use EvolutionCMS\eMCP\Services\ScopePolicy;
use EvolutionCMS\eMCP\Services\SecurityPolicy;
use EvolutionCMS\eMCP\Support\JsonRpcPayload;
use EvolutionCMS\eMCP\Support\TransportError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EnsureMcpScopes
{
    public function __construct(
        private readonly ScopePolicy $scopePolicy,
        private readonly SecurityPolicy $securityPolicy = new SecurityPolicy()
    ) {
    }

    public function handle(Request $request, Closure $next)
    {
        if ($this->authModeIsNone()) {
            return $next($request);
        }

        $oauth = $request->attributes->get('emcp.auth.mode') === 'oauth';
        if (!$oauth && !(bool)config('cms.settings.eMCP.auth.require_scopes', true)) {
            return $next($request);
        }

        if (!$this->hasAuthContext($request)) {
            return TransportError::response($request, 401, 'unauthenticated', 'Unauthenticated');
        }

        $serverHandle = trim((string)$request->route('server', ''));
        $method = $this->scopePolicy->resolveRequestedMethod($request);
        if ($method === null) {
            return $next($request);
        }

        $requiredScope = $this->scopePolicy->resolveRequiredScope(
            $serverHandle !== '' ? $serverHandle : null,
            $method
        );

        // Deny by default: unknown methods require admin scope unless explicitly mapped.
        $requiredScope = $requiredScope ?? 'mcp:admin';

        // For the check of the tool the server really runs (McpManagerController), here or in a worker.
        $request->attributes->set(JsonRpcPayload::GRANTED_SCOPES, $this->scopePolicy->requestScopes($request));

        $toolName = JsonRpcPayload::toolName($request);
        $toolScopes = $toolName === null ? [] : $this->scopePolicy->resolveToolScopes(
            $toolName, JsonRpcPayload::toolArguments($request), JsonRpcPayload::gateway($request)
        );
        // ExtrasAdmin checks these itself, behind the rate limit and with an audit entry. Only a client stopped here
        // for the admin scope hears about all of them now, to get them in one approval.
        if ($oauth && ExtrasAdmin::handles($method) && !$this->scopePolicy->requestHasScope($request, $requiredScope)) {
            $toolScopes = [...$toolScopes, ...$this->scopePolicy->resolveExtrasScopes(substr($method, strlen('admin/extras/')))];
        }
        $missing = array_values(array_filter(array_unique([$requiredScope, ...$toolScopes]),
            fn(string $scope): bool => !$this->scopePolicy->requestHasScope($request, $scope)));
        if ($missing !== []) {
            // No scope would help here: do not send an OAuth client to ask for one.
            if ($toolName !== null && $this->securityPolicy->isToolDenied($serverHandle, $toolName, JsonRpcPayload::toolArguments($request))) {
                return TransportError::response($request, 403, 'tool_denied', 'Tool denied by policy');
            }

            return self::denied($request, $missing);
        }
        $request->attributes->set('emcp.required_scope', $requiredScope);

        return $next($request);
    }

    /**
     * @param  non-empty-array<int, string>  $missing
     */
    public static function denied(Request $request, array $missing): JsonResponse
    {
        $headers = $request->attributes->get('emcp.auth.mode') === 'oauth' ? OAuthBridge::insufficientScope($request, $missing) : [];

        return TransportError::response($request, 403, 'scope_denied', "Scope denied: this call requires the [{$missing[0]}] scope.", $headers);
    }

    private function hasAuthContext(Request $request): bool
    {
        if ($request->attributes->has('emcp.auth.user_id')) {
            return true;
        }

        if ($request->attributes->has('sapi.jwt.payload')) {
            return true;
        }

        if ($request->attributes->has('sapi.jwt.user_id')) {
            return true;
        }

        if ($request->attributes->has('sapi.jwt.sub')) {
            return true;
        }

        return false;
    }

    private function authModeIsNone(): bool
    {
        $mode = strtolower(trim((string)config('cms.settings.eMCP.auth.mode', 'sapi_jwt')));

        return $mode === 'none';
    }
}
