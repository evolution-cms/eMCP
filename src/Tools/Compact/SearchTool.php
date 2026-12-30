<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Tools\Compact;

use EvolutionCMS\eMCP\Services\Compact\Catalog;
use EvolutionCMS\eMCP\Support\GatewayCall;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Name('evo.tools.search')]
final class SearchTool extends Tool
{
    private const DEFAULT_LIMIT = 5;

    public function __construct(private readonly ?Catalog $catalog = null)
    {
    }

    public function description(): string
    {
        $packages = array_map(
            static fn(array $package): string => $package['package'] . ' (' . implode(', ', $package['prefixes']) . ')',
            $this->catalog?->packages() ?? []
        );

        return 'Find the operations of this site and how to call them: the gateway tool to use, input schema, scopes. '
            . 'Without parameters it lists the packages and what each can do. Search with a few English keywords. '
            . 'Only operations you may use are returned.'
            . ($packages === [] ? '' : ' Packages: ' . implode(', ', $packages) . '.');
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->max(500)->description('English keywords, such as "refund request"'),
            'names' => $schema->array()->items($schema->string())->max(20)->description('Exact operation names to describe'),
            'package' => $schema->string()->max(200)->description('Only this package: its name or prefix, such as "afina"'),
            'category' => $schema->string()->enum(GatewayCall::CATEGORIES)->description('Only operations of this kind'),
            'detail' => $schema->string()->enum(['packages', 'names', 'full'])
                ->description('full: complete definitions (default). names: one line each, up to 50. packages: overview (default without filters)'),
            'limit' => $schema->integer()->min(1)->max(20)->description('Most definitions to return, default ' . self::DEFAULT_LIMIT),
        ];
    }

    public function handle(Request $request): Response
    {
        $request->validate([
            'query' => ['nullable', 'string', 'max:500'],
            'names' => ['nullable', 'array', 'max:20'],
            'names.*' => ['string'],
            'package' => ['nullable', 'string', 'max:200'],
            'category' => ['nullable', 'in:' . implode(',', GatewayCall::CATEGORIES)],
            'detail' => ['nullable', 'in:packages,names,full'],
            'limit' => ['nullable', 'integer', 'between:1,20'],
        ]);

        $filters = [
            trim((string)$request->get('query', '')),
            trim((string)$request->get('package', '')),
            (string)$request->get('category', ''),
            array_values(array_map('trim', (array)$request->get('names', []))),
        ];
        $detail = $request->get('detail') ?? ($filters === ['', '', '', []] ? 'packages' : 'full');
        $catalog = $this->catalog ?? new Catalog('', [], []);

        $answer = match ($detail) {
            'packages' => ['packages' => $catalog->packages()],
            'names' => $catalog->names(...$filters),
            default => $catalog->definitions(...[...$filters, (int)($request->get('limit') ?? self::DEFAULT_LIMIT)]),
        };

        return Response::text((string)json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
