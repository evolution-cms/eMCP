<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Services;

use EvolutionCMS\eMCP\Servers\CompactServer;
use EvolutionCMS\eMCP\Support\BackendCode;
use EvolutionCMS\eMCP\Support\GatewayCall;
use EvolutionCMS\eMCP\Tools\Compact\GatewayTool;
use Illuminate\Support\Str;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Tool;

final class SecurityPolicy
{
    public function isServerAllowed(string $serverHandle): bool
    {
        $allow = config('cms.settings.eMCP.security.allow_servers', ['*']);
        if (!is_array($allow) || $allow === []) {
            return false;
        }

        $serverHandle = trim($serverHandle);
        if ($serverHandle === '') {
            return false;
        }

        foreach ($allow as $pattern) {
            $pattern = trim((string)$pattern);
            if ($pattern === '') {
                continue;
            }

            if ($pattern === '*' || Str::is($pattern, $serverHandle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $arguments  tools/call arguments; they tell whether a built-in
     *                                           write tool stores backend code
     */
    public function isToolDenied(string $serverHandle, string $toolName, array $arguments = []): bool
    {
        $toolName = trim($toolName);
        if ($toolName === '') {
            return false;
        }

        if (
            $this->isSystemToolDenied($toolName)
            || $this->isWriteToolDenied($toolName, $arguments)
            || $this->isDestructiveToolDenied($toolName)
            || $this->isCodeWriteDenied($toolName, $arguments)
            || $this->isSpendDenied($toolName, $arguments)
        ) {
            return true;
        }

        return $this->matchesDenyList($serverHandle, $toolName);
    }

    /**
     * Whether `tools/list` should leave the tool out for the current user: it is on a deny list,
     * the site switched its kind (write, destructive, code, spend) off, or the user lacks the permission
     * it requires. Scopes do not hide a tool: a 403 lets an OAuth client ask for the missing one.
     */
    public function isToolHidden(string $serverHandle, string $toolName): bool
    {
        $toolName = trim($toolName);
        if ($toolName === '') {
            return false;
        }

        return $this->matchesDenyList($serverHandle, $toolName)
            || $this->isSystemToolDenied($toolName)
            || $this->isWriteToolDenied($toolName)
            || $this->isDestructiveToolDenied($toolName)
            || (($this->registry()?->isCodeTool($toolName) ?? false) && $this->isCodeWriteDenied($toolName))
            || $this->isSpendDenied($toolName)
            || $this->isGatewayClosed($toolName)
            || !$this->isToolPermitted($toolName);
    }

    /** A compact gateway for a kind of tools the site has switched off, or that this user may not call. */
    private function isGatewayClosed(string $toolName): bool
    {
        $on = static fn(string $kind): bool => (bool)config('cms.settings.eMCP.security.enable_' . $kind . '_tools', false);

        return match (GatewayCall::category($toolName)) {
            'write' => !$on('write'),
            'destructive' => !$on('write') || !$on('destructive'),
            'code' => !$on('write') || !$on('code') || !$this->mayWriteCode(),
            'spend' => !$on('spend'),
            default => false,
        };
    }

    /**
     * Take the tools this user may not call out of a server, whoever wrote it: a tool that is not
     * there can be neither listed nor called, over HTTP or stdio.
     */
    public function restrictServer(Server $server, string $serverHandle): void
    {
        $restrict = fn(array $tools): array => $this->visibleTools($serverHandle, $tools);

        // Laravel MCP has no public access to the list.
        (function () use ($restrict): void {
            $this->tools = $restrict($this->tools);
        })->call($server);

        // Of two tools with one name the server runs the first, so that one is judged.
        $served = [];
        (function () use (&$served): void {
            array_walk_recursive($this->tools, static function (mixed $tool) use (&$served): void {
                $served[] = $tool;
            });
        })->call($server);
        array_map($this->servedName(...), array_reverse($served));
    }

    /**
     * @param  array<int|string, mixed>  $tools  Tool objects, class names and ToolSearch groups
     * @return array<int|string, mixed>
     */
    private function visibleTools(string $serverHandle, array $tools): array
    {
        $visible = [];
        $groups = [];
        foreach ($tools as $key => $tool) {
            if (!is_array($tool)) {
                $name = $this->servedName($tool);
                // A call of a gateway name is judged by the tool inside, so only a real gateway may have one.
                $impostor = GatewayCall::isGateway($name) && !is_a($tool, GatewayTool::class, true);
                if (!$impostor && !$this->isToolHidden($serverHandle, $name)) {
                    $visible[] = $tool;
                }
                continue;
            }

            foreach ($this->visibleTools($serverHandle, $tool) as $grouped) {
                // The group's own tool runs its members without a tools/call of their own, so the
                // scopes of these would not be checked: they are listed directly instead.
                $name = $this->servedName($grouped);
                $registry = $this->registry();
                if ($registry === null || $registry->category($name) !== 'read' || $registry->raisedCategory($name) !== null) {
                    $visible[] = $grouped;
                } else {
                    $groups[$key][] = $grouped;
                }
            }
        }

        return $visible + $groups;
    }

    private function servedName(mixed $tool): string
    {
        $class = $tool instanceof Tool ? $tool::class : (string)$tool;
        if (!is_subclass_of($class, Tool::class)) {
            return '';
        }

        $name = $tool instanceof Tool ? $tool->name() : (ToolRegistry::resolveName($class) ?? app($class)->name());
        $this->registry()?->noteServed($name, $class);

        return $name;
    }

    private function matchesDenyList(string $serverHandle, string $toolName): bool
    {
        $global = $this->normalizePatterns(config('cms.settings.eMCP.security.deny_tools', []));
        $server = $this->serverToolDenyPatterns($serverHandle);

        foreach (array_merge($global, $server) as $pattern) {
            if ($pattern === '*') {
                return true;
            }

            if (Str::is($pattern, $toolName)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function isWriteToolDenied(string $toolName, array $arguments = []): bool
    {
        if ((bool)config('cms.settings.eMCP.security.enable_write_tools', false)) {
            return false;
        }

        return $this->isWriteTool($toolName, $arguments);
    }

    /** evo.logs and evo.settings: closed until the site opens them, whatever tokens it has already issued. */
    public function isSystemToolDenied(string $toolName): bool
    {
        return in_array(trim($toolName), ['evo.logs', 'evo.settings'], true)
            && !(bool)config('cms.settings.eMCP.security.enable_system_tools', false);
    }

    public function isDestructiveToolDenied(string $toolName): bool
    {
        if ((bool)config('cms.settings.eMCP.security.enable_destructive_tools', false)) {
            return false;
        }

        return $this->registry()?->isDestructiveTool($toolName) ?? false;
    }

    /**
     * SpendsMoney tools, unless the site allows spending.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function isSpendDenied(string $toolName, array $arguments = []): bool
    {
        if ((bool)config('cms.settings.eMCP.security.enable_spend_tools', false)) {
            return false;
        }

        return $this->registry()?->spendsMoney($toolName, $arguments) ?? false;
    }

    /**
     * Whether the instance refuses an Extras mutation over the API: it needs its own opt-in,
     * install the write policy as well, and uninstall the destructive policy on top.
     */
    public function isExtrasMutationDenied(string $operation): bool
    {
        if (
            !(bool)config('cms.settings.eMCP.security.enable_extras_mutations', false)
            || !(bool)config('cms.settings.eMCP.security.enable_write_tools', false)
        ) {
            return true;
        }

        return match ($operation) {
            'install' => false,
            'uninstall' => !(bool)config('cms.settings.eMCP.security.enable_destructive_tools', false),
            default => true,
        };
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function isCodeWriteDenied(string $toolName, array $arguments = []): bool
    {
        if ((bool)config('cms.settings.eMCP.security.enable_code_tools', false)) {
            return false;
        }

        return $this->writesCode($toolName, $arguments);
    }

    /**
     * Whether this call stores backend code (ExecutesCode tool, or a built-in write tool whose
     * arguments carry PHP or a code binding).
     *
     * @param  array<string, mixed>  $arguments
     */
    public function writesCode(string $toolName, array $arguments = []): bool
    {
        return $this->registry()?->writesCode(trim($toolName), $arguments) ?? false;
    }

    /**
     * Whether the current manager may make this call: the permission a RequiresPermission tool
     * declares, and for a call that stores backend code one of the permissions that already grant
     * PHP in the manager (BackendCode::permissions()). Other calls always pass here (the tools
     * check permissions themselves). A manager identity is required: no session (auth.mode=none,
     * CLI, a worker without an initiator) means no access. Role 1 passes like it does in the manager.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function isToolPermitted(string $toolName, array $arguments = []): bool
    {
        $toolName = trim($toolName);
        $permissions = $this->registry()?->permissionFor($toolName);
        $code = $this->writesCode($toolName, $arguments);
        if ($permissions === null && !$code) {
            return true;
        }

        if ($code && !$this->mayWriteCode()) {
            return false;
        }

        return $permissions === null || $this->hasAnyPermission($permissions);
    }

    private function mayWriteCode(): bool
    {
        return $this->hasAnyPermission(BackendCode::permissions());
    }

    /**
     * Whether a manager is signed in who holds one of the permissions, or is an administrator (role 1).
     *
     * @param  array<int, string>  $permissions
     */
    private function hasAnyPermission(array $permissions): bool
    {
        if (!function_exists('evo') || !evo()->isLoggedIn('mgr')) {
            return false;
        }

        if ((int)($_SESSION['mgrRole'] ?? 0) === 1) {
            return true;
        }

        foreach ($permissions as $permission) {
            if (evo()->hasPermission($permission, 'mgr')) {
                return true;
            }
        }

        return false;
    }

    /**
     * eMCP's own evo.write.* tools, plus contributed tools marked WritesSite.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function isWriteTool(string $toolName, array $arguments = []): bool
    {
        if (str_starts_with(trim($toolName), 'evo.write.')) {
            return true;
        }

        return $this->registry()?->isWriteTool($toolName, $arguments) ?? false;
    }

    private function registry(): ?ToolRegistry
    {
        if (!function_exists('app') || !app()->bound(ToolRegistry::class)) {
            return null;
        }

        return app(ToolRegistry::class);
    }

    /**
     * The tool a tools/call runs; for a compact gateway, the one inside.
     *
     * @param  array<string, mixed>  $jsonRpc
     */
    public function resolveToolName(array $jsonRpc): ?string
    {
        return GatewayCall::effective($jsonRpc)['name'] ?? null;
    }

    /**
     * @param  array<int, mixed>  $patterns
     * @return array<int, string>
     */
    private function normalizePatterns(mixed $patterns): array
    {
        if (!is_array($patterns)) {
            return [];
        }

        $result = [];

        foreach ($patterns as $pattern) {
            $pattern = trim((string)$pattern);
            if ($pattern !== '') {
                $result[] = $pattern;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * @return array<int, string>
     */
    private function serverToolDenyPatterns(string $serverHandle): array
    {
        $servers = config('mcp.servers', []);
        if (!is_array($servers)) {
            return [];
        }

        foreach ($servers as $server) {
            if (!is_array($server)) {
                continue;
            }

            if (trim((string)($server['handle'] ?? '')) !== trim($serverHandle)) {
                continue;
            }

            $patterns = $this->normalizePatterns($server['security']['deny_tools'] ?? []);
            // The compact server runs the tools of the content server: what that one denies stays denied.
            if (is_a((string)($server['class'] ?? ''), CompactServer::class, true) && $serverHandle !== CompactServer::SOURCE) {
                $patterns = [...$patterns, ...$this->serverToolDenyPatterns(CompactServer::SOURCE)];
            }

            return $patterns;
        }

        return [];
    }
}
