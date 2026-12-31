<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Tools\Compact;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('evo.tools.destructive')]
#[Description('Run an operation that deletes or irreversibly overwrites data. Tell the user what is lost and get their consent first.')]
final class DestructiveTool extends GatewayTool
{
}
