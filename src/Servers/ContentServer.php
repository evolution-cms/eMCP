<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Servers;

use EvolutionCMS\eMCP\Tools\Content\ContentGetTool;
use EvolutionCMS\eMCP\Tools\Content\ContentTreeTool;
use EvolutionCMS\eMCP\Tools\Content\ContentSearchTool;
use EvolutionCMS\eMCP\Tools\Content\ContentAncestorsTool;
use EvolutionCMS\eMCP\Tools\Content\ContentSiblingsTool;
use EvolutionCMS\eMCP\Tools\Elements\ElementsGetTool;
use EvolutionCMS\eMCP\Tools\Elements\ElementsListTool;
use EvolutionCMS\eMCP\Tools\ModelCatalog\ModelGetTool;
use EvolutionCMS\eMCP\Tools\ModelCatalog\ModelListTool;
use EvolutionCMS\eMCP\Tools\System\LogsTool;
use EvolutionCMS\eMCP\Tools\System\SettingsTool;
use EvolutionCMS\eMCP\Tools\Write\CacheClearTool;
use EvolutionCMS\eMCP\Tools\Write\ContentCreateTool;
use EvolutionCMS\eMCP\Tools\Write\ContentPublishTool;
use EvolutionCMS\eMCP\Tools\Write\ContentUpdateTool;
use EvolutionCMS\eMCP\Tools\Write\ElementsSaveTool;
use EvolutionCMS\eMCP\Services\SecurityPolicy;
use EvolutionCMS\eMCP\Services\ToolRegistry;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Contracts\Transport;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('eMCP Content Server')]
#[Version('2.0.0')]
#[Instructions('Evolution CMS content, elements, logs and settings. Every call runs as the token owner with their manager permissions; evo.write.* tools and evo.settings with set change the site and need the mcp:write scope.')]
/** Expose the current Evo toolset together with extra tools registered on the content server. */
class ContentServer extends Server
{
    protected array $tools = [
        ContentSearchTool::class,
        ContentGetTool::class,
        ContentTreeTool::class,
        ContentAncestorsTool::class,
        ContentSiblingsTool::class,
        ModelListTool::class,
        ModelGetTool::class,
        ElementsListTool::class,
        ElementsGetTool::class,
        // evo.write.* tools are hidden and refused unless security.enable_write_tools is on,
        // and refused unless the token carries the write scope; each one re-checks the user's manager permissions.
        ContentUpdateTool::class,
        ContentCreateTool::class,
        ContentPublishTool::class,
        ElementsSaveTool::class,
        CacheClearTool::class,
        // Listed only for managers with the permission of the matching manager page.
        LogsTool::class,
        // Reads without `set`; a call with `set` is a write call (ToolRegistry::isWriteTool()).
        SettingsTool::class,
    ];

    /** Handle under which extras contribute tools (ToolProvider::server()). */
    public const HANDLE = 'content';

    public function __construct(Transport $transport)
    {
        // Tools other extras registered through ToolRegistry / mcp.servers[].extra_tools.
        foreach (app(ToolRegistry::class)->toolsFor(self::HANDLE) as $class) {
            if (!in_array($class, $this->tools, true)) {
                $this->tools[] = $class;
            }
        }

        // Leave out what this user may not call (deny_tools, tools switched off for the site, missing
        // RequiresPermission). This also covers the local transport, which has no HTTP policy layer.
        $policy = app(SecurityPolicy::class);
        $this->tools = array_values(array_filter(
            $this->tools,
            static fn(string $class): bool => !$policy->isToolHidden(self::HANDLE, (string)ToolRegistry::resolveName($class))
        ));

        parent::__construct($transport);
    }

    protected array $resources = [];

    protected array $prompts = [];
}
