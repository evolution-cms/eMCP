<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Tools\Compact;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('evo.tools.code')]
#[Description('Run an operation that stores code the server executes: snippets, plugins, code bindings. Show the user the code first.')]
final class CodeTool extends GatewayTool
{
}
