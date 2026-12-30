<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Services\Compact;

use EvolutionCMS\eMCP\Servers\CompactServer;
use EvolutionCMS\eMCP\Servers\ContentServer;
use EvolutionCMS\eMCP\Services\ScopePolicy;
use EvolutionCMS\eMCP\Services\SecurityPolicy;
use EvolutionCMS\eMCP\Services\ServerRegistry;
use EvolutionCMS\eMCP\Services\ToolRegistry;
use EvolutionCMS\eMCP\Support\GatewayCall;
use EvolutionCMS\eMCP\Support\ToolError;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Transport\FakeTransporter;

/** The tools of the content server as the compact server finds, describes and guards them. */
final class Catalog
{
    /** @var array<string, Tool|class-string<Tool>> */
    private array $tools = [];

    /**
     * @param  iterable<Tool|class-string<Tool>>  $tools
     * @param  array<int, string>|null  $scopes  null when scopes are not enforced for this caller
     */
    public function __construct(private readonly string $handle, private readonly ?array $scopes, iterable $tools)
    {
        foreach ($tools as $tool) {
            $name = $tool instanceof Tool ? $tool->name() : (string)ToolRegistry::resolveName($tool);
            if ($name === '') {
                $tool = app($tool);
                $name = $tool->name();
            }
            // Of two tools with one name the content server runs the first.
            $this->tools[$name] ??= $tool;
        }
    }

    /**
     * What the content server would serve this user, less what the compact server's own deny list names.
     *
     * @param  array<int, string>|null  $scopes
     */
    public static function of(string $handle, ?array $scopes): self
    {
        $policy = app(SecurityPolicy::class);
        $server = self::contentServer();
        $policy->restrictServer($server, CompactServer::SOURCE);

        $catalog = new self($handle, $scopes, self::toolsOf($server));
        $catalog->tools = array_filter(
            $catalog->tools,
            static fn(string $name): bool => !$policy->isToolHidden($handle, $name),
            ARRAY_FILTER_USE_KEY
        );

        return $catalog;
    }

    /**
     * Every tool of the content server whoever may use it, for the search index.
     *
     * @return list<Tool>
     */
    public static function everyTool(): array
    {
        $server = self::contentServer();
        // The server itself leaves out what the user may not call, and a command has no user.
        $tools = [
            ...self::toolsOf($server),
            ...Arr::flatten((new \ReflectionClass($server))->getDefaultProperties()['tools'] ?? []),
            ...app(ToolRegistry::class)->toolsFor(CompactServer::SOURCE),
        ];

        return array_map(static fn(Tool|string $tool): Tool => $tool instanceof Tool ? $tool : app($tool), $tools);
    }

    private static function contentServer(): Server
    {
        $class = app(ServerRegistry::class)->resolveWebServerClassByHandle(CompactServer::SOURCE) ?? ContentServer::class;
        $server = app()->make($class, ['transport' => new FakeTransporter()]);
        $server->start();

        return $server;
    }

    /** @return list<Tool|class-string<Tool>> */
    private static function toolsOf(Server $server): array
    {
        $tools = [];
        (function () use (&$tools): void {
            array_walk_recursive($this->tools, static function (mixed $tool) use (&$tools): void {
                $tools[] = $tool;
            });
        })->call($server);

        return $tools;
    }

    public function tool(string $name): Tool|string|null
    {
        return $this->tools[$name] ?? null;
    }

    /**
     * Why a gateway may not make this call, as a tool error payload; null when it may.
     *
     * @param  mixed  $parameters  arguments of the gateway: name and arguments of the operation
     * @return array<string, mixed>|null
     */
    public function refuse(string $gateway, string $name, mixed $parameters): ?array
    {
        $usage = 'Pass {"name": "<operation>", "arguments": {...}}, as evo.tools.search describes the operation.';
        if (!is_array($parameters) || !is_string($parameters['name'] ?? null) || trim($parameters['name']) === '') {
            return ToolError::payload('invalid', 'No operation is named. ' . $usage);
        }
        $unknown = array_diff(array_keys($parameters), ['name', 'arguments']);
        if ($unknown !== []) {
            return ToolError::payload('invalid', 'Unknown parameter ' . implode(', ', $unknown) . '. ' . $usage);
        }
        $arguments = $parameters['arguments'] ?? [];
        if (!is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
            return ToolError::payload('invalid', '`arguments` must be an object. ' . $usage);
        }

        $tool = $this->tool($name);
        if ($tool === null) {
            return ToolError::payload('not_found', "There is no operation [{$name}] for you. Find one with evo.tools.search.", 404);
        }

        $policy = app(SecurityPolicy::class);
        if ($policy->isToolDenied($this->handle, $name, $arguments)) {
            return ToolError::payload('forbidden', "The site does not allow [{$name}] with these arguments.", 403);
        }
        if (!$policy->isToolPermitted($name, $arguments)) {
            return ToolError::payload('forbidden', "Your manager permissions do not allow [{$name}].", 403);
        }
        $missing = $this->missingScopes($name, $arguments, $gateway);
        if ($missing !== []) {
            return ToolError::payload('forbidden', "[{$name}] through {$gateway} needs " . implode(', ', $missing) . '.', 403);
        }

        $category = app(ToolRegistry::class)->category($name, $arguments);
        if (!GatewayCall::covers((string)GatewayCall::category($gateway), $category)) {
            $right = GatewayCall::gatewayFor($category);

            return ToolError::payload('emcp.wrong_gateway', "Call [{$name}] with these arguments through {$right}.", 422, ['gateway' => $right]);
        }

        $errors = InputValidator::errors($arguments, $this->instance($tool)->toArray()['inputSchema'] ?? []);

        return $errors === [] ? null
            : ToolError::payload('invalid', "The arguments do not match the input schema of [{$name}].", 422, ['errors' => $errors]);
    }

    /**
     * Installed packages with the number of operations of each kind the caller may use.
     *
     * @return list<array<string, mixed>>
     */
    public function packages(): array
    {
        $packages = [];
        $registry = app(ToolRegistry::class);
        foreach ($this->matching() as $name => $tool) {
            [$package, $description] = PackageMap::of($tool, $name);
            $packages[$package] ??= ['package' => $package, 'description' => $description, 'prefixes' => [], 'operations' => []];
            $prefix = strtok($name, '.') . '.*';
            if (!in_array($prefix, $packages[$package]['prefixes'], true)) {
                $packages[$package]['prefixes'][] = $prefix;
            }
            $category = $registry->category($name);
            $packages[$package]['operations'][$category] = ($packages[$package]['operations'][$category] ?? 0) + 1;
        }

        return array_values($packages);
    }

    /**
     * Name, gateway and first sentence of every match: a table of contents without schemas.
     *
     * @param  array<int, string>  $names
     * @return array{tools: list<array<string, string>>, hasMore: bool}
     */
    public function names(string $query, string $package, string $category, array $names): array
    {
        $registry = app(ToolRegistry::class);
        $result = [];
        $found = $this->ranked($query, $this->matching($package, $category, $names), 50);
        foreach ($found['tools'] as $name => $tool) {
            $summary = trim((string)preg_replace('/\s+/', ' ', $this->instance($tool)->description()));
            $summary = preg_match('/^(?:(?:Read-only|DESTRUCTIVE|Destructive)[^.:]*[.:]\s*)?(.+?[.:;])\s/u', $summary, $match) ? $match[1] : $summary;
            $result[] = [
                'name' => $name,
                'gateway' => GatewayCall::gatewayFor($registry->category($name)),
                'summary' => mb_strimwidth($summary, 0, 160, '...'),
            ];
        }

        return ['tools' => $result, 'hasMore' => $found['hasMore']];
    }

    /**
     * Full definitions, best match first.
     *
     * @param  array<int, string>  $names
     * @return array{tools: list<array<string, mixed>>, hasMore: bool}
     */
    public function definitions(string $query, string $package, string $category, array $names, int $limit): array
    {
        $found = $this->ranked($query, $this->matching($package, $category, $names), $names === [] ? $limit : count($names));
        $tools = [];
        foreach ($found['tools'] as $name => $tool) {
            $tools[] = $this->describe($name, $this->instance($tool));
        }

        return ['tools' => $tools, 'hasMore' => $found['hasMore']];
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(string $name, Tool $tool): array
    {
        $registry = app(ToolRegistry::class);
        $scopes = new ScopePolicy();
        $definition = $tool->toArray();
        $annotations = (array)($definition['annotations'] ?? []) + $registry->annotationsFor($name);
        $raised = $registry->raisedCategory($name);
        $category = $registry->category($name);
        $gateway = GatewayCall::gatewayFor($category);
        $raisedGateway = GatewayCall::gatewayFor($raised !== null && !GatewayCall::covers($category, $raised) ? $raised : $category);

        return array_filter([
            'name' => $name,
            'package' => PackageMap::of($tool, $name)[0],
            'gateway' => $gateway,
            'categories' => $registry->categories($name),
            'scopes' => ['mcp:call', ...$scopes->resolveToolScopes($name, [], $gateway)],
            // Some arguments make it another kind of call; a call through the wrong gateway names the right one.
            'some_calls_need' => $raised === null ? null : [
                'gateway' => $raisedGateway,
                'scopes' => array_values(array_unique([
                    ...$scopes->resolveToolScopes($name, [], $raisedGateway),
                    ...$scopes->resolveToolScopes($name, [], GatewayCall::gatewayFor($raised)),
                ])),
            ],
            'description' => $tool->description(),
            'annotations' => $annotations === [] ? null : $annotations,
            'inputSchema' => $definition['inputSchema'] ?? ['type' => 'object'],
            'outputSchema' => $definition['outputSchema'] ?? null,
        ], static fn(mixed $value): bool => $value !== null);
    }

    /**
     * @param  array<int, string>  $names
     * @return array<string, Tool|class-string<Tool>>
     */
    private function matching(string $package = '', string $category = '', array $names = []): array
    {
        $registry = app(ToolRegistry::class);
        $package = mb_strtolower(rtrim(trim($package), '.*'));

        $result = [];
        foreach ($this->tools as $name => $tool) {
            if (($names !== [] && !in_array($name, $names, true))
                || ($category !== '' && !in_array($category, [...$registry->categories($name), $registry->raisedCategory($name)], true))
                || $this->missingScopes($name, [], GatewayCall::gatewayFor($registry->category($name))) !== []
            ) {
                continue;
            }
            if ($package !== '') {
                $owner = mb_strtolower(PackageMap::of($tool, $name)[0]);
                if (!in_array($package, [$owner, substr((string)strrchr('/' . $owner, '/'), 1), strtok($name, '.')], true)) {
                    continue;
                }
            }
            $tool = $this->instance($tool);
            if ($tool->eligibleForRegistration()) {
                $result[$name] = $tool;
            }
        }

        return $result;
    }

    /**
     * Scored by the words of Laravel MCP's own ToolSearch and, where the site has an index for it,
     * by meaning: the two orders are added up (reciprocal rank fusion).
     *
     * @param  array<string, Tool>  $tools
     * @return array{tools: array<string, Tool>, hasMore: bool}
     */
    private function ranked(string $query, array $tools, int $limit): array
    {
        if (trim($query) === '') {
            return ['tools' => array_slice($tools, 0, $limit, true), 'hasMore' => count($tools) > $limit];
        }

        $words = array_column((new ToolRanking(array_values($tools)))->search($query, count($tools))['tools'], 'name');
        $scores = self::fused($words, app(ToolVectors::class)->rank($query, $tools));
        $ranked = [];
        foreach (array_slice(array_keys($scores), 0, $limit) as $name) {
            $ranked[$name] = $tools[$name];
        }

        return ['tools' => $ranked, 'hasMore' => count($scores) > $limit];
    }

    /**
     * @param  list<string>  $words  names by the words they share with the query
     * @param  list<string>  $meaning  every name that has a vector, the closest first
     * @return array<string, float>
     */
    public static function fused(array $words, array $meaning): array
    {
        $scores = [];
        // Everything is somewhat close to any query; those further down are no matches.
        foreach (array_slice($meaning, 0, 20) as $rank => $name) {
            $scores[$name] = 1.0 / (61 + $rank);
        }
        foreach ($words as $rank => $name) {
            // The weight of words was measured on questions in other words and in other languages.
            // For a tool that is not in the index yet the words stand for its meaning too.
            $scores[$name] = ($scores[$name] ?? 0.0) + (in_array($name, $meaning, true) ? 0.5 : 1.5) / (61 + $rank);
        }
        arsort($scores);

        return $scores;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<int, string>
     */
    private function missingScopes(string $name, array $arguments = [], ?string $gateway = null): array
    {
        $policy = new ScopePolicy();

        return $this->scopes === null ? [] : $policy->lacking($policy->resolveToolScopes($name, $arguments, $gateway), $this->scopes);
    }

    private function instance(Tool|string $tool): Tool
    {
        return $tool instanceof Tool ? $tool : app($tool);
    }
}
