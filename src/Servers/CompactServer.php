<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Servers;

use EvolutionCMS\eMCP\Services\Compact\Catalog;
use EvolutionCMS\eMCP\Support\GatewayCall;
use EvolutionCMS\eMCP\Tools\Compact\CodeTool;
use EvolutionCMS\eMCP\Tools\Compact\DestructiveTool;
use EvolutionCMS\eMCP\Tools\Compact\ReadTool;
use EvolutionCMS\eMCP\Tools\Compact\SearchTool;
use EvolutionCMS\eMCP\Tools\Compact\SpendTool;
use EvolutionCMS\eMCP\Tools\Compact\WriteTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/**
 * Every tool of the content server behind six: a search and one gateway per kind of operation.
 *
 * A gateway answers exactly as the tool inside does, since that tool runs through the same
 * Laravel MCP handler. Policy, scopes and audit judge the tool inside (GatewayCall) before the
 * server runs; Catalog::refuse() judges it again right before the call.
 */
#[Name('eMCP Compact Server')]
#[Version('1.0.0')]
#[Instructions('Evolution CMS and its extras behind a few tools. Find an operation with evo.tools.search (search in English), then call the gateway it names with {"name": "<operation>", "arguments": {...}} that match its inputSchema. Every call runs as the token owner with their manager permissions. When instructions name a tool such as evo.content.get, it is an operation here: load its schema with evo.tools.search {"names": ["evo.content.get"]}.')]
class CompactServer extends Server
{
    public const HANDLE = 'compact';

    /** Handle of the server whose tools are served. */
    public const SOURCE = ContentServer::HANDLE;

    protected array $tools = [
        SearchTool::class,
        ReadTool::class,
        WriteTool::class,
        DestructiveTool::class,
        CodeTool::class,
        SpendTool::class,
    ];

    protected array $resources = [];

    protected array $prompts = [];

    private ?Catalog $catalog = null;

    private ?string $refusal = null;

    /**
     * The configured servers with the compact one next to an enabled content server. A site's own
     * mcp.php replaces the packaged list, so one published before the compact server lacks it; an
     * entry of its own, also a disabled one, is left as it is.
     */
    public static function configured(mixed $servers): mixed
    {
        if (!is_array($servers)) {
            return $servers;
        }

        $source = null;
        foreach ($servers as $server) {
            if (!is_array($server)) {
                continue;
            }
            if (($server['handle'] ?? null) === self::HANDLE || is_a((string)($server['class'] ?? ''), self::class, true)) {
                return $servers;
            }
            if (($server['handle'] ?? null) === self::SOURCE && !empty($server['enabled']) && ($server['transport'] ?? 'web') === 'web') {
                $source = $server;
            }
        }
        if ($source !== null) {
            unset($source['extra_tools'], $source['tool_names']);
            $servers[] = ['handle' => self::HANDLE, 'class' => self::class, 'route' => '/mcp/' . self::HANDLE] + $source;
        }

        return $servers;
    }

    /**
     * Load the operations the current user may see. Until then nothing can be found or called.
     *
     * @param  array<int, string>|null  $grantedScopes  null when scopes are not enforced for this caller
     */
    public function open(string $handle, ?array $grantedScopes): void
    {
        $this->catalog = Catalog::of($handle, $grantedScopes);
        $this->tools = array_map(
            fn(mixed $tool): mixed => $tool === SearchTool::class ? new SearchTool($this->catalog) : $tool,
            $this->tools
        );
    }

    /** Error code of a gateway call that was refused here, for the audit log. */
    public function refusal(): ?string
    {
        return $this->refusal;
    }

    protected function runMethodHandle(JsonRpcRequest $request, ServerContext $context): iterable|JsonRpcResponse
    {
        $call = GatewayCall::effective(['method' => $request->method, 'params' => $request->params]);
        $gateway = $call['gateway'] ?? null;
        if ($gateway === null || !$context->tools()->contains(static fn($tool): bool => $tool->name() === $gateway)) {
            return parent::runMethodHandle($request, $context);
        }

        $catalog = $this->catalog ?? new Catalog(self::HANDLE, [], []);
        $refusal = $catalog->refuse($gateway, $call['name'], $request->params['arguments'] ?? []);
        if ($refusal !== null) {
            $this->refusal = (string)$refusal['error'];

            return JsonRpcResponse::result($request->id, [
                'content' => [['type' => 'text', 'text' => json_encode($refusal, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]],
                'isError' => true,
            ]);
        }

        $gateways = $this->tools;
        try {
            $this->tools = [$catalog->tool($call['name'])];
            $inside = $this->createContext();
        } finally {
            $this->tools = $gateways;
        }
        // Mirrored headers belong to the schema the client knows, the one of the gateway.
        $inside->headers = null;

        return parent::runMethodHandle(new JsonRpcRequest(
            $request->id,
            $request->method,
            ['name' => $call['name'], 'arguments' => $call['arguments']] + $request->params,
        ), $inside);
    }
}
