<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Support;

use Illuminate\Http\Request;

/**
 * The JSON-RPC body of a request, decoded once and shared by the middleware that needs it
 * (scope check, rate limit, permission gate).
 */
final class JsonRpcPayload
{
    /** Request attribute with the scopes a call must be covered by; absent when scopes are not enforced. */
    public const GRANTED_SCOPES = 'emcp.scopes.granted';

    private const ATTRIBUTE = 'emcp.jsonrpc.payload';

    /**
     * @return array<string, mixed>|null null when the body is empty or not a JSON object
     */
    public static function of(Request $request): ?array
    {
        $cached = $request->attributes->get(self::ATTRIBUTE);
        if (is_array($cached)) {
            return $cached;
        }
        if ($cached === false) {
            return null;
        }

        $rawBody = $request->getContent();
        $payload = is_string($rawBody) && trim($rawBody) !== '' ? json_decode($rawBody, true) : null;
        $payload = is_array($payload) ? $payload : null;

        $request->attributes->set(self::ATTRIBUTE, $payload ?? false);

        return $payload;
    }

    public static function method(Request $request): ?string
    {
        $method = trim((string)(self::of($request)['method'] ?? ''));

        return $method !== '' ? $method : null;
    }

    /**
     * Tool a `tools/call` runs, null for any other method. For a gateway of the compact server
     * it is the tool inside (GatewayCall), as for the arguments below.
     */
    public static function toolName(Request $request): ?string
    {
        return GatewayCall::effective(self::of($request) ?? [])['name'] ?? null;
    }

    /** The compact gateway that carries the call, null for a direct one. */
    public static function gateway(Request $request): ?string
    {
        return GatewayCall::effective(self::of($request) ?? [])['gateway'] ?? null;
    }

    /**
     * Arguments of a `tools/call` (empty for any other method).
     *
     * @return array<string, mixed>
     */
    public static function toolArguments(Request $request): array
    {
        return self::argumentsOf(self::of($request) ?? []);
    }

    /**
     * @param  array<string, mixed>  $jsonRpc
     * @return array<string, mixed>
     */
    public static function argumentsOf(array $jsonRpc): array
    {
        return GatewayCall::effective($jsonRpc)['arguments'] ?? [];
    }
}
