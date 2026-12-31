<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Services;

use EvolutionCMS\eMCP\Support\LazyText;
use EvolutionCMS\eMCP\Support\ManagerUrl;
use EvolutionCMS\eOpenAuthServer\AccessController;
use EvolutionCMS\eOpenAuthServer\AppCatalog;
use EvolutionCMS\eOpenAuthServer\CallbackPattern;
use EvolutionCMS\eOpenAuthServer\ClientRegistry;
use EvolutionCMS\eOpenAuthServer\Connections;
use EvolutionCMS\eOpenAuthServer\Credentials;
use EvolutionCMS\eOpenAuthServer\InvalidInput;
use EvolutionCMS\eOpenAuthServer\ManualClients;
use EvolutionCMS\eOpenAuthServer\Issuer;
use EvolutionCMS\eOpenAuthServer\ResourceRegistry;
use EvolutionCMS\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

final class OAuthBridge
{
    /** @var array<string, string> MCP servers registered as OAuth resources, path => handle */
    private static array $registered = [];

    public static function register(ServerRegistry $servers): void
    {
        self::linkPages();
        self::$registered = [];
        if (!self::enabled()) {
            return;
        }

        $registry = app(ResourceRegistry::class);
        $scopes = TokenService::deferredScopeLabels();
        // Older eOAuth2Server versions grant every requested scope on a plain "Allow": offer them the defaults only.
        if (!defined($registry::class . '::CHOOSES_SCOPES')) {
            $scopes = array_intersect_key($scopes, array_flip(TokenService::DEFAULT_SCOPES));
        }
        foreach ($servers->allEnabled() as $server) {
            if ($server['transport'] === 'web' && preg_match('~^[A-Za-z0-9_-]+$~D', $server['handle'])) {
                $handle = $server['handle'];
                try {
                    $registry->register(self::path($handle), 'Evolution CMS MCP · ' . $handle, $scopes, TokenService::DEFAULT_SCOPES,
                        static fn(int $userId): array => self::mayUse($userId, $handle) ? array_keys($scopes) : []);
                } catch (\LogicException $e) {
                    // E.g. an api_prefix with a dot. This runs while the site boots: tokens keep working, OAuth is not offered.
                    Log::warning('eMCP: no OAuth sign-in for [' . self::path($handle) . ']: ' . $e->getMessage());
                    continue;
                }
                self::$registered[self::path($handle)] = $handle;
            }
        }
    }

    public static function authenticate(Request $request, string $token): bool
    {
        $resource = self::resource($request);
        if ($resource === null) {
            return false;
        }
        [$origin, $path, $registration] = $resource;
        $credential = app(Credentials::class)->access($token, $origin . $path);
        if ($credential === null || app(ClientRegistry::class)->find($credential->client_id) === null) {
            return false;
        }
        $userId = (int)$credential->user_id;
        // Unknown names are dropped first: normalizeScopes() throws on them.
        $granted = array_intersect(explode(' ', $credential->scopes), TokenService::KNOWN_SCOPES);
        $scopes = array_values(array_intersect(
            app(TokenService::class)->normalizeScopes($granted), ($registration['allowedScopes'])($userId),
        ));
        if ($scopes === []) {
            return false;
        }

        $request->attributes->set('emcp.auth.mode', 'oauth');
        $request->attributes->set('emcp.auth.token_id', 'oauth:' . $credential->digest);
        $request->attributes->set('emcp.auth.user_id', $userId);
        $request->attributes->set('emcp.auth.scopes', $scopes);

        return true;
    }

    /** Challenge for a 401: names every scope of the resource. */
    public static function headers(Request $request, ?string $error = null): array
    {
        $resource = self::resource($request);

        return $resource === null ? [] : self::challenge($resource, array_keys($resource[2]['scopes']), $error);
    }

    /**
     * Challenge for a 403 to an OAuth client: the granted scopes plus the missing ones, since a
     * client replaces its grant with what it asks for next. Empty when a missing scope is not
     * registered (a renamed one), as asking again could not help.
     *
     * @param  array<int, string>  $missing
     */
    public static function insufficientScope(Request $request, array $missing): array
    {
        $resource = self::resource($request);
        if ($resource === null) {
            return [];
        }
        $registered = array_keys($resource[2]['scopes']);
        if (array_diff($missing, $registered) !== []) {
            return [];
        }
        $granted = array_intersect((array)$request->attributes->get('emcp.auth.scopes', []), $registered);

        return self::challenge($resource, array_unique([...$granted, ...$missing]), 'insufficient_scope');
    }

    private static function challenge(array $resource, array $scopes, ?string $error): array
    {
        [$origin, $path] = $resource;
        $metadata = $origin . '/.well-known/oauth-protected-resource' . $path;
        $challenge = 'Bearer resource_metadata="' . $metadata . '", scope="' . implode(' ', $scopes) . '"';
        if ($error !== null) {
            $challenge .= ', error="' . $error . '"';
        }

        return ['WWW-Authenticate' => $challenge, 'Access-Control-Expose-Headers' => 'WWW-Authenticate'];
    }

    /**
     * The addresses a chat connects to, as OAuth announces them: the issuer's origin and the path of each
     * registered MCP server the manager may use. The site URL may differ from the issuer (www, http).
     *
     * @return array<string, string> address => resource name
     */
    public static function chatAddresses(int $userId): array
    {
        $origin = self::enabled() ? app(Issuer::class)->origin() : null;
        $addresses = [];
        foreach ($origin === null ? [] : self::$registered as $path => $handle) {
            $resource = app(ResourceRegistry::class)->find($path);
            if ($resource !== null && self::mayUse($userId, $handle)) {
                $addresses[$origin . $path] = (string)$resource['name'];
            }
        }

        return $addresses;
    }

    /** The "OAuth access" page links back to the MCP pages, for the managers who may open them. */
    private static function linkPages(): void
    {
        if (!class_exists(ResourceRegistry::class) || !app()->bound(ResourceRegistry::class)
            || !method_exists($registry = app(ResourceRegistry::class), 'addPage')) {
            return;
        }

        $mayUseMcp = static fn(): bool => (bool)evo()->hasPermission((string)config('cms.settings.eMCP.acl.permission', 'emcp'), 'mgr');
        if ((bool)config('cms.settings.eMCP.tokens.self_service', true)) {
            $registry->addPage(new LazyText(static fn(): string => (string)__('eMCP::global.menu_tokens')),
                new LazyText(static fn(): string => ManagerUrl::page('tokens')), $mayUseMcp);
        }
        $registry->addPage(new LazyText(static fn(): string => (string)__('eMCP::global.menu_settings')),
            new LazyText(static fn(): string => ManagerUrl::page('settings')),
            static fn(): bool => $mayUseMcp() && (bool)evo()->hasPermission('settings', 'mgr'));
    }

    /** True when OAuth sign-in works and the installed eOAuth2Server has the connection management API. */
    public static function manageable(): bool
    {
        return self::enabled() && app(Issuer::class)->origin() !== null && class_exists(Connections::class) && class_exists(ManualClients::class)
            && class_exists(AppCatalog::class) && method_exists(Connections::class, 'forUser')
            && method_exists(Connections::class, 'revokeForUser') && method_exists(ManualClients::class, 'createForUser');
    }

    /** Path of the "OAuth access" manager page of eOAuth2Server, or null when it is not installed. */
    public static function accessPath(): ?string
    {
        return class_exists(AccessController::class) && defined(AccessController::class . '::PATH') ? AccessController::PATH : null;
    }

    /**
     * Live connections of a manager to MCP resources only, newest first. Null when they could not be read.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function connections(int $userId): ?array
    {
        if (!self::manageable()) {
            return [];
        }
        try {
            $origin = (string)app(Issuer::class)->origin();
            $prefix = $origin . self::path('');
            $items = app(Connections::class)->forUser($userId);
        } catch (\Throwable) {
            return null;
        }

        // A server that is off now still counts, its connection would work again; a resource of another package does not.
        $items = array_filter($items, static fn($item): bool => is_array($item) && is_string($item['family'] ?? null)
            && is_string($item['resource'] ?? null)
            && preg_match('~^' . preg_quote($prefix, '~') . '[A-Za-z0-9_-]+$~D', $item['resource']) === 1
            && (isset(self::$registered[$path = substr($item['resource'], strlen($origin))])
                || app(ResourceRegistry::class)->find($path) === null));

        // What the connection may do: a granted scope brings the ones it includes.
        return array_values(array_map(static function (array $item): array {
            $known = array_intersect((array)($item['scopes'] ?? []), TokenService::KNOWN_SCOPES);

            return ['scopes' => app(TokenService::class)->normalizeScopes($known)] + $item;
        }, $items));
    }

    /** Ends one of the manager's own MCP connections. False for anything else, including other resources. */
    public static function disconnect(int $userId, string $family): bool
    {
        if (preg_match('~^[a-f0-9]{64}$~D', $family) !== 1) {
            return false;
        }
        foreach (self::connections($userId) ?? [] as $connection) {
            if (hash_equals($connection['family'], $family)) {
                try {
                    return app(Connections::class)->revokeForUser($userId, $family);
                } catch (\Throwable) {
                    return false;
                }
            }
        }

        return false;
    }

    /**
     * Enabled applications that can get a manually created client.
     *
     * @return list<array{key: string, name: string, callbacks: list<string>, exact: bool}>
     */
    public static function manualApps(): array
    {
        if (!self::manageable()) {
            return [];
        }
        try {
            $apps = app(AppCatalog::class)->enabled();
        } catch (\Throwable) {
            return [];
        }
        $result = [];
        foreach ($apps as $app) {
            if (!in_array('manual', $app['registration'] ?? [], true)) {
                continue;
            }
            $exact = array_values(array_filter($app['callbacks'], static fn($callback): bool => is_string($callback)
                && (CallbackPattern::parse($callback)?->isExact() ?? false)));
            $result[] = ['key' => (string)$app['key'], 'name' => (string)$app['name'], 'callbacks' => $exact, 'exact' => $exact !== []];
        }

        return $result;
    }

    /**
     * The manager's own manual clients. Null when they could not be read, so that a failure is not shown as "no clients".
     *
     * @return list<array<string, mixed>>|null
     */
    public static function manualClients(int $userId): ?array
    {
        if (!self::manageable()) {
            return [];
        }
        try {
            return array_values(app(ManualClients::class)->forUser($userId));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A blank callback means the exact ones of the application; patterns need an explicit callback.
     *
     * @return array{client_id: string, client_secret: string, created_at: int}
     * @throws \InvalidArgumentException whose message is a key under eMCP::global.connections.errors
     */
    public static function createManualClient(int $userId, string $appKey, string $callback, string $name): array
    {
        if (!self::manageable()) {
            throw new \InvalidArgumentException('unavailable');
        }
        if (!in_array($appKey, array_column(self::manualApps(), 'key'), true)) {
            throw new \InvalidArgumentException('app_unknown');
        }
        $callback = trim($callback);
        try {
            return app(ManualClients::class)->createForUser($userId, $appKey, $callback === '' ? [] : [$callback], $name);
        } catch (InvalidInput $e) {
            throw new \InvalidArgumentException(match (true) {
                $e->field === 'redirect_uris' && $e->reason === 'required' => 'callback_required',
                $e->field === 'redirect_uris' => 'callback_invalid',
                $e->field === 'name' => 'name_invalid',
                default => 'app_unknown',
            });
        } catch (\Throwable) {
            throw new \InvalidArgumentException('unavailable');
        }
    }

    public static function deleteManualClient(int $userId, string $clientId): bool
    {
        if (!self::manageable() || preg_match('~^[\x21-\x7e]{1,200}$~D', $clientId) !== 1) {
            return false;
        }
        try {
            return app(ManualClients::class)->deleteForUser($userId, $clientId);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function mayUse(int $userId, string $handle): bool
    {
        $user = User::query()->with('attributes')->find($userId);
        $identity = app(ManagerIdentity::class);
        if ($user === null || $identity->refusalReason($user) !== null || !app(SecurityPolicy::class)->isServerAllowed($handle)) {
            return false;
        }

        return $identity->runAs($user, static fn(): bool => (bool)evo()->hasPermission(
            (string)config('cms.settings.eMCP.acl.permission', 'emcp'), 'mgr',
        ));
    }

    private static function enabled(): bool
    {
        // OAuth metadata lives at the root of the host, which a site in a subfolder does not serve.
        if (defined('EVO_BASE_URL') && trim((string)EVO_BASE_URL, '/') !== '') {
            return false;
        }

        return config('cms.settings.eMCP.enable', true) && config('cms.settings.eMCP.mode.api', true)
            && strtolower(trim((string)config('cms.settings.eMCP.auth.mode', 'pat'))) === 'pat'
            && config('cms.settings.eMCP.auth.oauth.enabled', true)
            && class_exists(ResourceRegistry::class) && app()->bound(ResourceRegistry::class);
    }

    private static function resource(Request $request): ?array
    {
        if (!self::enabled()) {
            return null;
        }
        $issuer = app(Issuer::class);
        if (!$issuer->matches($request)) {
            return null;
        }
        $path = self::path((string)$request->route('server', ''));
        $registration = app(ResourceRegistry::class)->find($path);

        // A trailing slash names the same resource; the challenge points to the canonical address.
        $requested = $request->getPathInfo();

        return $registration === null || ($requested !== $path && $requested !== $path . '/') ? null : [$issuer->origin(), $path, $registration];
    }

    private static function path(string $handle): string
    {
        $prefix = trim((string)config('cms.settings.eMCP.route.api_prefix', 'mcp'), '/');

        return ($prefix === '' ? '/' : '/' . $prefix . '/') . $handle;
    }
}
