<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Tools\Compact;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('evo.tools.write')]
#[Description('Run an operation that changes the site or a connected service without deleting data, storing code or spending money. It may overwrite values.')]
final class WriteTool extends GatewayTool
{
}
