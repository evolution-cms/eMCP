<?php

declare(strict_types=1);

namespace Illuminate\Http {
    class Bag
    {
        private array $items = [];

        public function __construct(array $items = [])
        {
            foreach ($items as $key => $value) {
                $this->set($key, $value);
            }
        }

        public function set(string $key, mixed $value): void
        {
            $this->items[strtolower($key)] = $value;
        }

        public function get(string $key, mixed $default = null): mixed
        {
            return $this->items[strtolower($key)] ?? $default;
        }

        public function has(string $key): bool
        {
            return isset($this->items[strtolower($key)]);
        }
    }

    class Request
    {
        public Bag $attributes;
        public Bag $headers;

        public function __construct(private array $body = [], array $headers = [], private string $path = '/mcp/content')
        {
            $this->attributes = new Bag();
            $this->headers = new Bag($headers);
        }

        public function getContent(): string
        {
            return (string)json_encode($this->body);
        }

        public function route(string $key, mixed $default = null): mixed
        {
            return $key === 'server' ? 'content' : $default;
        }

        public function getPathInfo(): string
        {
            return $this->path;
        }
    }

    class JsonResponse
    {
        public Bag $headers;

        public function __construct(public array $body, public int $status = 200, array $headers = [])
        {
            $this->headers = new Bag($headers);
        }
    }
}

namespace Illuminate\Support {
    class Str
    {
        public static function contains(string $haystack, string $needle): bool
        {
            return str_contains($haystack, $needle);
        }

        public static function is(string $pattern, string $value): bool
        {
            return fnmatch($pattern, $value);
        }
    }
}

namespace EvolutionCMS\eOpenAuthServer {
    use Illuminate\Http\Request;

    // The same checks as the real registry, so a registration it would refuse fails here too.
    final class ResourceRegistry
    {
        public const CHOOSES_SCOPES = true;

        public array $resources = [];

        public function register(string $path, string $name, array $scopes, array $defaultScopes, \Closure $allowedScopes): void
        {
            if (!preg_match('~^/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+$~D', $path) || isset($this->resources[$path])) {
                throw new \LogicException('Invalid or duplicate OAuth resource path');
            }
            if ($defaultScopes === [] || array_diff($defaultScopes, array_keys($scopes))) {
                throw new \LogicException('Default scopes must belong to the OAuth resource');
            }
            $this->resources[$path] = compact('name', 'scopes', 'defaultScopes', 'allowedScopes');
        }

        public array $pageList = [];

        public function addPage(string|\Stringable $label, string|\Stringable $url, ?\Closure $visible = null): void
        {
            $this->pageList[] = compact('label', 'url', 'visible');
        }

        /** As the real registry shows them to the current manager. */
        public function pages(): array
        {
            $pages = [];
            foreach ($this->pageList as $page) {
                if ($page['visible'] === null || ($page['visible'])()) {
                    $pages[] = [(string)$page['label'], (string)$page['url']];
                }
            }

            return $pages;
        }

        public function find(string $path): ?array
        {
            return $this->resources[$path] ?? null;
        }
    }

    final class Issuer
    {
        public function origin(): string
        {
            return 'https://site.example';
        }

        public function matches(Request $request): bool
        {
            return true;
        }
    }

    final class ClientRegistry
    {
        public function find(string $id): ?array
        {
            return $id === 'client' ? ['name' => 'Client'] : null;
        }
    }

    final class Credentials
    {
        public string $scopes = '';

        public function access(string $secret, string $resource): ?object
        {
            return $secret !== 'eoas_valid' || $resource !== 'https://site.example/mcp/content' ? null
                : (object)['client_id' => 'client', 'user_id' => 42, 'scopes' => $this->scopes, 'digest' => 'digest'];
        }
    }
}

namespace EvolutionCMS\Models {
    class User
    {
        public static function query(): self
        {
            return new self();
        }

        public function with(string $relation): self
        {
            return $this;
        }

        public function find(int $id): ?self
        {
            return $id === 42 ? $this : null;
        }
    }
}

namespace EvolutionCMS\eMCP\Services {
    final class ServerRegistry
    {
        public function allEnabled(): array
        {
            return [['transport' => 'web', 'handle' => 'content'], ['transport' => 'local', 'handle' => 'cli']];
        }
    }

    final class ManagerIdentity
    {
        public ?string $refusal = null;

        public function refusalReason(object $user): ?string
        {
            return $this->refusal;
        }

        public function runAs(object $user, \Closure $callback): mixed
        {
            return $callback();
        }
    }
}

namespace Illuminate\Support\Facades {
    final class Log
    {
        public static array $warnings = [];

        public static function warning(string $message): void
        {
            self::$warnings[] = $message;
        }
    }
}

namespace {
    use EvolutionCMS\eMCP\Middleware\EnsureApiPat;
    use EvolutionCMS\eMCP\Middleware\EnsureMcpScopes;
    use EvolutionCMS\eMCP\Services\ExtrasAdmin;
    use EvolutionCMS\eMCP\Services\ManagerIdentity;
    use EvolutionCMS\eMCP\Services\OAuthBridge;
    use EvolutionCMS\eMCP\Services\ScopePolicy;
    use EvolutionCMS\eMCP\Services\SecurityPolicy;
    use EvolutionCMS\eMCP\Services\ServerRegistry;
    use EvolutionCMS\eMCP\Services\TokenService;
    use EvolutionCMS\eOpenAuthServer\ClientRegistry;
    use EvolutionCMS\eOpenAuthServer\Credentials;
    use EvolutionCMS\eOpenAuthServer\Issuer;
    use EvolutionCMS\eOpenAuthServer\ResourceRegistry;
    use Illuminate\Http\JsonResponse;
    use Illuminate\Http\Request;

    define('EVO_MANAGER_URL', 'https://site.test/manager/');

    foreach (['Support/TraceContext', 'Support/ScopeLabel', 'Support/LazyText', 'Support/ManagerUrl', 'Support/TransportError', 'Support/GatewayCall', 'Support/JsonRpcPayload', 'Services/TokenService', 'Services/ScopePolicy',
        'Services/SecurityPolicy', 'Services/OAuthBridge', 'Services/ExtrasAdmin', 'Middleware/EnsureApiPat', 'Middleware/EnsureMcpScopes'] as $file) {
        require_once __DIR__ . '/../../src/' . $file . '.php';
    }

    $config = ['cms.settings.eMCP.auth.mode' => 'pat', 'cms.settings.eMCP.trace.generate_if_missing' => false];
    $permitted = true;

    function config(string $key, mixed $default = null): mixed
    {
        return $GLOBALS['config'][$key] ?? $default;
    }

    function __(string $key): string
    {
        $value = require __DIR__ . '/../../lang/' . ($GLOBALS['locale'] ?? 'en') . '/global.php';
        foreach (explode('.', substr($key, strlen('eMCP::global.'))) as $part) {
            $value = $value[$part] ?? $key;
        }

        return $value;
    }

    function evo(): object
    {
        return new class {
            public function hasPermission(string $permission, string $context): bool
            {
                return $permission === 'emcp' ? $GLOBALS['permitted'] : ($permission === 'settings' && ($GLOBALS['settingsPermitted'] ?? false));
            }
        };
    }

    function app(?string $class = null): object
    {
        return $class !== null ? $GLOBALS['services'][$class] : new class {
            public function bound(string $class): bool
            {
                return isset($GLOBALS['services'][$class]);
            }
        };
    }

    function assertSame(mixed $expected, mixed $actual, string $message): void
    {
        if ($actual !== $expected) {
            throw new RuntimeException($message . ' (got ' . var_export($actual, true) . ')');
        }
    }

    function challengeScopes(JsonResponse $response): ?array
    {
        return preg_match('~scope="([^"]*)"~', (string)$response->headers->get('WWW-Authenticate'), $m) ? explode(' ', $m[1]) : null;
    }

    /** Runs the request through token authentication, the scope check and, for admin/extras/*, ExtrasAdmin. */
    function call(string $method, string $grant, array $params = [], string $token = 'eoas_valid', string $path = '/mcp/content'): JsonResponse
    {
        app(Credentials::class)->scopes = $grant;
        $request = new Request(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params],
            $token === '' ? [] : ['Authorization' => 'Bearer ' . $token], $path,
        );
        $GLOBALS['lastRequest'] = $request;
        $policy = new ScopePolicy();

        return (new EnsureApiPat(new TokenService()))->handle($request, static fn(Request $request): JsonResponse =>
            (new EnsureMcpScopes($policy))->handle($request, static fn(Request $request): JsonResponse => ExtrasAdmin::handles($method)
                ? (new ExtrasAdmin($policy, new SecurityPolicy()))->handle($request, $method) : new JsonResponse([])));
    }

    /** @return array<int, string> sorted scopes the request ended up with */
    function grantedScopes(): array
    {
        $scopes = $GLOBALS['lastRequest']->attributes->get('emcp.auth.scopes', []);
        sort($scopes);

        return $scopes;
    }

    $identity = new ManagerIdentity();
    $registry = new ResourceRegistry();
    $services = [
        ResourceRegistry::class => $registry,
        Issuer::class => new Issuer(),
        ClientRegistry::class => new ClientRegistry(),
        Credentials::class => new Credentials(),
        TokenService::class => new TokenService(),
        SecurityPolicy::class => new SecurityPolicy(),
        ManagerIdentity::class => $identity,
    ];
    $all = TokenService::KNOWN_SCOPES;

    // Registration: the scopes, defaults and labels of the tokens page, whatever the site switches say.
    OAuthBridge::register(new ServerRegistry());

    // "OAuth access" links back to the MCP pages the manager may open, in the manager's language.
    $wasPermitted = $permitted;
    $permitted = true;
    assertSame([['MCP tokens', 'https://site.test/manager/emcp/tokens']], $registry->pages(), 'Without the settings permission only the tokens page');
    $settingsPermitted = true;
    $locale = 'uk';
    $uk = require __DIR__ . '/../../lang/uk/global.php';
    assertSame([[$uk['menu_tokens'], 'https://site.test/manager/emcp/tokens'], [$uk['menu_settings'], 'https://site.test/manager/emcp/settings']],
        $registry->pages(), 'Both pages, labelled when the access page is shown');
    $locale = 'en';
    $permitted = false;
    assertSame([], $registry->pages(), 'No MCP permission, no links');
    [$settingsPermitted, $permitted] = [false, $wasPermitted];

    // The address for chats is OAuth's: the issuer's origin and the registered path, not the site URL.
    $wasPermitted = $permitted;
    $permitted = true;
    assertSame(['https://site.example/mcp/content' => 'Evolution CMS MCP · content'], OAuthBridge::chatAddresses(42), 'A chat gets the address OAuth knows');
    $permitted = false;
    assertSame([], OAuthBridge::chatAddresses(42), 'No address for a manager who may not use the server');
    $permitted = $wasPermitted;
    assertSame(['/mcp/content'], array_keys($registry->resources), 'Only web servers are OAuth resources');
    $resource = $registry->find('/mcp/content');
    assertSame($all, array_keys($resource['scopes']), 'OAuth offers every known scope');
    assertSame(['mcp:read', 'mcp:call'], $resource['defaultScopes'], 'Only read and call are preselected');
    assertSame(TokenService::scopeLabels(), array_map('strval', $resource['scopes']), 'OAuth and the tokens page share the labels');
    foreach ($resource['scopes'] as $scope => $label) {
        assertSame(false, (string)$label === '' || str_contains((string)$label, '::'), "Scope {$scope} must have an English label");
    }
    // eOAuth2Server switches to the manager's language after the providers have booted.
    $locale = 'uk';
    $ukrainian = (require __DIR__ . '/../../lang/uk/global.php')['scopes']['read'];
    assertSame($ukrainian, (string)$resource['scopes']['mcp:read'], 'A label is translated when the approval page prints it');
    $locale = 'en';
    assertSame($all, $resource['allowedScopes'](42), 'A permitted manager may grant every scope');
    assertSame([], $resource['allowedScopes'](7), 'An unknown user may grant nothing');
    $view = (string)file_get_contents(__DIR__ . '/../../views/manager/tokens.blade.php');
    assertSame(false, str_contains($view, 'mcp:'), 'The tokens page must not keep its own scope list');

    // A prefix OAuth cannot name must not stop the site from booting; an empty one is the root.
    $config['cms.settings.eMCP.route.api_prefix'] = 'v1.0/mcp';
    OAuthBridge::register(new ServerRegistry());
    assertSame(1, count(\Illuminate\Support\Facades\Log::$warnings), 'It is logged');
    assertSame([], OAuthBridge::chatAddresses(42), 'and no OAuth address is offered');
    $config['cms.settings.eMCP.route.api_prefix'] = '';
    OAuthBridge::register(new ServerRegistry());
    assertSame(true, isset($registry->resources['/content']), 'An empty prefix puts the server at the root');
    unset($config['cms.settings.eMCP.route.api_prefix'], $registry->resources['/content'], $registry->resources['/mcp/content']);
    OAuthBridge::register(new ServerRegistry());

    // 401: every scope of the resource.
    foreach (['', 'eoas_unknown'] as $token) {
        $response = call('tools/list', '', token: $token);
        assertSame(401, $response->status, 'A missing or unknown token is refused');
        assertSame($all, challengeScopes($response), 'A 401 names every scope of the resource');
    }

    // Granted scopes are normalized as token scopes are; unknown names are dropped, not fatal.
    assertSame(200, call('tools/list', 'mcp:code')->status, 'A scope that implies mcp:read lets the client list tools');
    assertSame(['mcp:call', 'mcp:code', 'mcp:read', 'mcp:write'], grantedScopes(), 'Implied scopes are added');
    assertSame('oauth', $lastRequest->attributes->get('emcp.auth.mode'), 'The request is marked as an OAuth one');
    assertSame(200, call('tools/list', 'mcp:read  retired:scope * MCP:ADMIN')->status, 'Unknown scopes do not fail the request');
    assertSame(['mcp:read'], grantedScopes(), 'Unknown scopes and the wildcard grant nothing');
    assertSame(401, call('tools/list', 'retired:scope *')->status, 'A grant without known scopes is refused');
    assertSame(401, call('tools/list', '')->status, 'An empty grant is refused');
    assertSame(200, call('tools/list', 'mcp:read', path: '/mcp/content/')->status, 'A trailing slash names the same resource');
    $response = call('tools/list', '', token: '', path: '/mcp/content/');
    assertSame(401, $response->status, 'A trailing slash without a token is a 401');
    assertSame(true, str_contains((string)$response->headers->get('WWW-Authenticate'), 'resource_metadata="https://site.example/.well-known/oauth-protected-resource/mcp/content"'), 'The challenge names the canonical address');
    assertSame(401, call('tools/list', 'mcp:read', path: '/mcp/content//')->status, 'Two slashes are another path');
    assertSame(401, call('tools/list', 'mcp:read', path: '/mcp/content/dispatch')->status, 'A token is valid for its resource only');

    // The manager behind the grant is checked on every request.
    $permitted = false;
    assertSame(401, call('tools/list', 'mcp:read')->status, 'A manager who lost the eMCP permission is refused');
    $permitted = true;
    $identity->refusal = 'blocked';
    assertSame(401, call('tools/list', 'mcp:read')->status, 'A blocked manager is refused');
    $identity->refusal = null;

    // 403: granted scopes plus the missing ones, each once.
    $config['cms.settings.eMCP.security.enable_write_tools'] = true;
    $response = call('tools/call', 'mcp:read', ['name' => 'evo.write.content.update']);
    assertSame(403, $response->status, 'A write tool needs the write scope');
    assertSame(['mcp:read', 'mcp:call', 'mcp:write'], challengeScopes($response), 'A 403 names granted and missing scopes');
    assertSame(true, str_contains($response->headers->get('WWW-Authenticate'), 'error="insufficient_scope"'), 'A 403 names its error');
    assertSame(200, call('tools/call', 'mcp:write', ['name' => 'evo.write.content.update'])->status, 'The write scope passes the scope check');
    $config['cms.settings.eMCP.auth.require_scopes'] = false;
    assertSame(403, call('tools/call', 'mcp:read')->status, 'require_scopes = false does not lift OAuth scopes');
    unset($config['cms.settings.eMCP.auth.require_scopes']);

    // A tool the site has off: no scope would help, so none is asked for.
    $config['cms.settings.eMCP.security.enable_write_tools'] = false;
    $response = call('tools/call', 'mcp:read', ['name' => 'evo.write.content.update']);
    assertSame('tool_denied', $response->body['error']['code'] ?? null, 'The answer is the site policy');
    assertSame(null, challengeScopes($response), 'and not a challenge');
    unset($config['cms.settings.eMCP.security.enable_write_tools']);

    // Extras check more scopes than the middleware does, and answer the same way.
    assertSame(['mcp:read', 'mcp:admin'], challengeScopes(call('admin/extras/list', 'mcp:read')), 'Extras need the admin scope');
    $response = call('admin/extras/uninstall', 'mcp:admin mcp:write');
    assertSame('scope_denied', $response->body['error']['code'], 'Uninstall needs the destructive scope');
    assertSame('mcp:admin', $lastRequest->attributes->get('emcp.required_scope'), 'ExtrasAdmin says so, behind the rate limit and with an audit entry');
    assertSame(['mcp:admin', 'mcp:write', 'mcp:read', 'mcp:call', 'mcp:destructive'], challengeScopes($response), 'An Extras 403 names granted and missing scopes');
    $response = call('admin/extras/uninstall', 'mcp:read');
    $asked = challengeScopes($response);
    assertSame(['mcp:read', 'mcp:admin', 'mcp:write', 'mcp:destructive'], $asked, 'The first Extras 403 names every scope the operation needs');
    assertSame('extras_mutations_disabled', call('admin/extras/uninstall', implode(' ', $asked))->body['error']['code'] ?? null,
        'Granting what the first 403 asked for passes every scope check');

    // Site switches bind a full OAuth grant too, and more scopes would not help, so there is no challenge.
    $full = implode(' ', $all);
    $switches = ['enable_extras_mutations', 'enable_write_tools', 'enable_destructive_tools'];
    foreach ($switches as $off) {
        foreach ($switches as $switch) {
            $config['cms.settings.eMCP.security.' . $switch] = $switch !== $off;
        }
        $response = call('admin/extras/uninstall', $full);
        assertSame('extras_mutations_disabled', $response->body['error']['code'] ?? null, "Uninstall over OAuth needs {$off}");
        assertSame(null, challengeScopes($response), 'A site switch is not a missing scope');
    }

    // A renamed scope is not registered: asking the client to request it would only fail.
    $config['cms.settings.eMCP.auth.write_scope'] = 'site:write';
    $response = call('tools/call', $full, ['name' => 'evo.write.content.update']);
    assertSame(403, $response->status, 'A renamed scope cannot be granted over OAuth');
    assertSame(null, challengeScopes($response), 'A renamed scope is not advertised');
    unset($config['cms.settings.eMCP.auth.write_scope']);

    // An eOAuth2Server whose approval page grants whatever is requested is offered the defaults only.
    $legacy = new class {
        public array $resources = [];

        public function register(string $path, string $name, array $scopes, array $defaultScopes, \Closure $allowedScopes): void
        {
            $this->resources[$path] = compact('name', 'scopes', 'defaultScopes', 'allowedScopes');
        }

        public function find(string $path): ?array
        {
            return $this->resources[$path] ?? null;
        }
    };
    $services[ResourceRegistry::class] = $legacy;
    OAuthBridge::register(new ServerRegistry());
    assertSame(['mcp:read', 'mcp:call'], array_keys($legacy->find('/mcp/content')['scopes']), 'Without the permission choice only the defaults are offered');
    assertSame(['mcp:read', 'mcp:call'], $legacy->find('/mcp/content')['allowedScopes'](42), 'Without the permission choice only the defaults can be granted');
    assertSame(['mcp:read', 'mcp:call'], challengeScopes(call('tools/list', '', token: '')), 'The 401 asks for the defaults only');
    assertSame(200, call('tools/list', $full)->status, 'A grant from an older approval still lists tools');
    assertSame(['mcp:call', 'mcp:read'], grantedScopes(), 'A grant from an older approval keeps the defaults only');
    $response = call('tools/call', $full, ['name' => 'evo.write.content.update']);
    assertSame([403, null], [$response->status, challengeScopes($response)], 'A write call is refused without asking for a scope that cannot be granted');
    $services[ResourceRegistry::class] = $registry;

    // Turned off, or without eOpenAuthServer: no OAuth, no challenge.
    $config['cms.settings.eMCP.auth.oauth.enabled'] = false;
    $response = call('tools/list', 'mcp:read');
    assertSame([401, null], [$response->status, challengeScopes($response)], 'auth.oauth.enabled = false turns OAuth off');
    unset($config['cms.settings.eMCP.auth.oauth.enabled'], $services[ResourceRegistry::class]);
    OAuthBridge::register(new ServerRegistry());
    $response = call('tools/list', 'mcp:read');
    assertSame([401, null], [$response->status, challengeScopes($response)], 'Without eOpenAuthServer an OAuth token is unknown');

    echo "OAuth bridge checks passed.\n";
}
