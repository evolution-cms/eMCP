<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Tools\Compact;

use EvolutionCMS\eMCP\Support\ToolError;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/** One gateway of the compact server. CompactServer runs the operation inside; the class only describes the call. */
abstract class GatewayTool extends Tool
{
    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required()->description('Operation name from evo.tools.search'),
            'arguments' => $schema->object()->description('Arguments that match the inputSchema of the operation'),
        ];
    }

    public function handle(): Response
    {
        return ToolError::make('refused', 'This gateway works only on the compact server.');
    }
}
