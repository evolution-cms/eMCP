<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Tools\Compact;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('evo.tools.read')]
#[Description('Run a read operation: it changes nothing. One operation per call.')]
final class ReadTool extends GatewayTool
{
}
