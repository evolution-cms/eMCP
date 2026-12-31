<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Support;

/**
 * The gateway tools of the compact server, and the call one of them carries.
 *
 * `evo.tools.write` with `{"name": "evo.write.cache.clear", "arguments": {}}` is a call of
 * evo.write.cache.clear. Everything that judges, limits or records a tools/call asks for the
 * effective call here, so a compact call passes the same checks as a direct one.
 */
final class GatewayCall
{
    public const PREFIX = 'evo.tools.';
    public const SEARCH = 'evo.tools.search';

    /**
     * Operation categories, the least privileged first. A call belongs to the highest one that applies.
     * Code is the highest: what the server executes can also delete data and spend money.
     */
    public const CATEGORIES = ['read', 'write', 'destructive', 'spend', 'code'];

    public static function isGateway(string $toolName): bool
    {
        return self::category($toolName) !== null;
    }

    /** Category of a gateway, null for any other tool (evo.tools.search included). */
    public static function category(string $toolName): ?string
    {
        $toolName = trim($toolName);
        if (!str_starts_with($toolName, self::PREFIX)) {
            return null;
        }
        $category = substr($toolName, strlen(self::PREFIX));

        return in_array($category, self::CATEGORIES, true) ? $category : null;
    }

    public static function gatewayFor(string $category): string
    {
        return self::PREFIX . $category;
    }

    /** Whether a gateway may carry a call of this category: its own and the less privileged ones. */
    public static function covers(string $gatewayCategory, string $category): bool
    {
        return array_search($gatewayCategory, self::CATEGORIES, true) >= array_search($category, self::CATEGORIES, true);
    }

    /**
     * The tool a tools/call really runs. A gateway that names no tool stands for itself, and a
     * gateway inside a gateway is not opened again: it is no tool of the catalog.
     *
     * @param  array<string, mixed>  $jsonRpc
     * @return array{name: string, arguments: array<string, mixed>, gateway: string|null}|null null for other methods
     */
    public static function effective(array $jsonRpc): ?array
    {
        if (trim(self::text($jsonRpc['method'] ?? null)) !== 'tools/call') {
            return null;
        }

        $params = $jsonRpc['params'] ?? null;
        $name = trim(self::text(is_array($params) ? ($params['name'] ?? null) : null));
        if ($name === '') {
            return null;
        }
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        if (!self::isGateway($name)) {
            return ['name' => $name, 'arguments' => $arguments, 'gateway' => null];
        }

        $inner = trim(self::text($arguments['name'] ?? null));
        if ($inner === '') {
            return ['name' => $name, 'arguments' => [], 'gateway' => $name];
        }

        return ['name' => $inner, 'arguments' => is_array($arguments['arguments'] ?? null) ? $arguments['arguments'] : [], 'gateway' => $name];
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string)$value : '';
    }
}
