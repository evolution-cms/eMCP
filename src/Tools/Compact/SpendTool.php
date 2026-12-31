<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Tools\Compact;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('evo.tools.spend')]
#[Description('Run an operation that can cost money: a refund, paid generation, paid API credits, a purchase. Tell the user the amount or an estimate and get their consent first.')]
final class SpendTool extends GatewayTool
{
}
