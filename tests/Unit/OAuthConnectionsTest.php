<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer {
    final class InvalidInput extends \InvalidArgumentException
    {
        public function __construct(public readonly string $field, public readonly string $reason)
        {
            parent::__construct($field . ': ' . $reason);
        }
    }

    final class ResourceRegistry
    {
        public function find(string $path): ?array
        {
            return in_array($path, $GLOBALS['otherResources'] ?? [], true) ? ['name' => 'Another package'] : null;
        }
    }

    final class Issuer
    {
        public ?string $origin = 'https://site.example';

        public function origin(): ?string
        {
            return $this->origin;
        }
    }

    final class CallbackPattern
    {
        private function __construct(private bool $exact)
        {
        }

        public static function parse(string $pattern): ?self
        {
            return new self(!str_contains($pattern, '*'));
        }

        public function isExact(): bool
        {
            return $this->exact;
        }
    }

    final class AccessController
    {
        public const PATH = 'eoas/access';
    }

    final class AppCatalog
    {
        public function enabled(): array
        {
            return [
                'gemini' => ['key' => 'gemini', 'name' => 'Google Gemini', 'registration' => ['manual'], 'callbacks' => ['https://gemini.example/cb', 'https://gemini.example/r/*']],
                'chatgpt' => ['key' => 'chatgpt', 'name' => 'ChatGPT', 'registration' => ['cimd', 'dcr'], 'callbacks' => ['https://chat.example/cb']],
                'copilot' => ['key' => 'copilot', 'name' => 'Copilot', 'registration' => ['manual'], 'callbacks' => ['https://copilot.example/*']],
            ];
        }
    }

    final class Connections
    {
        public function forUser(int $userId): array
        {
            return array_values(array_filter($GLOBALS['connections'], static fn(array $c): bool => $c['user'] === $userId && !$c['ended']));
        }

        public function revokeForUser(int $userId, string $family): bool
        {
            foreach ($GLOBALS['connections'] as &$connection) {
                if ($connection['family'] === $family && $connection['user'] === $userId && !$connection['ended']) {
                    $connection['ended'] = true;

                    return true;
                }
            }

            return false;
        }
    }

    final class ManualClients
    {
        public function createForUser(int $userId, string $appKey, array $redirectUris = [], string $name = ''): array
        {
            $GLOBALS['created'][] = [$userId, $appKey, $redirectUris, $name];
            if (!in_array($appKey, ['gemini', 'copilot', 'chatgpt'], true)) {
                throw new InvalidInput('app', 'unknown');
            }
            if ($redirectUris === [] && $appKey === 'copilot') {
                throw new InvalidInput('redirect_uris', 'required');
            }
            if ($redirectUris !== [] && $redirectUris[0] !== 'https://copilot.example/x') {
                throw new InvalidInput('redirect_uris', 'invalid');
            }
            if (strlen($name) > 100) {
                throw new InvalidInput('name', 'invalid');
            }
            $GLOBALS['clients'][] = ['client_id' => 'cid' . count($GLOBALS['clients']), 'user_id' => $userId];

            return ['client_id' => 'cid', 'client_secret' => 'secret', 'created_at' => 1];
        }

        public function forUser(int $userId): array
        {
            return array_values(array_filter($GLOBALS['clients'], static fn(array $c): bool => $c['user_id'] === $userId));
        }

        public function deleteForUser(int $userId, string $clientId): bool
        {
            foreach ($GLOBALS['clients'] as $i => $client) {
                if ($client['client_id'] === $clientId && $client['user_id'] === $userId) {
                    unset($GLOBALS['clients'][$i]);

                    return true;
                }
            }

            return false;
        }
    }
}

namespace {
    use EvolutionCMS\eMCP\Services\OAuthBridge;
    use EvolutionCMS\eMCP\Services\TokenService;
    use EvolutionCMS\eOpenAuthServer\Connections;
    use EvolutionCMS\eOpenAuthServer\Issuer;
    use EvolutionCMS\eOpenAuthServer\ManualClients;
    use EvolutionCMS\eOpenAuthServer\ResourceRegistry;
    use EvolutionCMS\eOpenAuthServer\AppCatalog;

    require_once __DIR__ . '/../../src/Services/TokenService.php';
    require_once __DIR__ . '/../../src/Services/OAuthBridge.php';

    $config = [];
    $services = [];
    $clients = [];
    $created = [];

    function config(string $key, mixed $default = null): mixed
    {
        return $GLOBALS['config'][$key] ?? $default;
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

    function check(mixed $expected, mixed $actual, string $message): void
    {
        if ($actual !== $expected) {
            throw new RuntimeException($message . ' (got ' . var_export($actual, true) . ')');
        }
    }

    function connection(string $family, int $user, string $resource): array
    {
        return ['family' => $family, 'user' => $user, 'ended' => false, 'resource' => $resource, 'scopes' => ['mcp:destructive', 'retired'], 'app_name' => 'App', 'host' => 'h'];
    }

    $mine = str_repeat('a', 64);
    $other = str_repeat('b', 64);
    $foreign = str_repeat('c', 64);
    $site = str_repeat('d', 64);
    $connections = [
        connection($mine, 1, 'https://site.example/mcp/content'),
        connection($other, 2, 'https://site.example/mcp/content'),
        connection($foreign, 1, 'https://site.example/other/resource'),
        connection($site, 1, 'https://evil.example/mcp/content'),
    ];

    // Without eOAuth2Server's registry nothing is offered.
    check(false, OAuthBridge::manageable(), 'No registry, no management');
    check([], OAuthBridge::connections(1), 'No connections without OAuth');
    check(false, OAuthBridge::disconnect(1, $mine), 'Nothing to disconnect without OAuth');
    check([], OAuthBridge::manualApps(), 'No apps without OAuth');

    $services = [
        ResourceRegistry::class => new ResourceRegistry(),
        Issuer::class => new Issuer(),
        Connections::class => new Connections(),
        ManualClients::class => new ManualClients(),
        AppCatalog::class => new AppCatalog(),
        TokenService::class => new TokenService(),
    ];
    check(true, OAuthBridge::manageable(), 'OAuth with the management API is manageable');
    $services[Issuer::class]->origin = null;
    check(false, OAuthBridge::manageable(), 'A disabled or misconfigured issuer offers no sign-in');
    check([], OAuthBridge::manualApps(), 'and no manual clients');
    check('eoas/access', OAuthBridge::accessPath(), 'but the access page, where it is fixed, stays reachable');
    check(false, str_contains(file_get_contents(dirname(__DIR__, 2) . '/src/Http/Controllers/SettingsPageController.php'), 'manageable()'),
        'The settings page links to it whether or not sign-in works');
    $services[Issuer::class]->origin = 'https://site.example';
    check('eoas/access', OAuthBridge::accessPath(), 'The access page path comes from the package');

    $config['cms.settings.eMCP.auth.oauth.enabled'] = false;
    check([], OAuthBridge::connections(1), 'auth.oauth.enabled = false hides connections');
    unset($config['cms.settings.eMCP.auth.oauth.enabled']);

    check([$mine], array_column(OAuthBridge::connections(1), 'family'), 'Only own MCP connections are listed');
    check(['mcp:destructive', 'mcp:write', 'mcp:read', 'mcp:call'], OAuthBridge::connections(1)[0]['scopes'], 'With everything their scopes allow');
    $otherResources = ['/mcp/content'];
    check([], OAuthBridge::connections(1), 'A resource another package registered under the same prefix is not MCP');
    check(false, OAuthBridge::disconnect(1, $mine), 'and cannot be ended here');
    $otherResources = [];

    check(false, OAuthBridge::disconnect(1, $other), 'Another manager connection cannot be ended');
    check(false, OAuthBridge::disconnect(1, $foreign), 'A connection to another resource cannot be ended here');
    check(false, OAuthBridge::disconnect(1, $site), 'A connection to another origin cannot be ended here');
    check(false, OAuthBridge::disconnect(1, 'not-a-family'), 'A malformed family is refused');
    check(false, OAuthBridge::disconnect(1, strtoupper($mine)), 'The family format is strict');
    check(false, $connections[1]['ended'] || $connections[2]['ended'] || $connections[3]['ended'], 'Refused calls end nothing');
    check(true, OAuthBridge::disconnect(1, $mine), 'An own connection is ended');
    check(false, OAuthBridge::disconnect(1, $mine), 'It cannot be ended twice');
    check([], OAuthBridge::connections(1), 'The ended connection is gone');

    check(['gemini', 'copilot'], array_column(OAuthBridge::manualApps(), 'key'), 'Only apps that take a manual client are offered');
    check([true, false], array_column(OAuthBridge::manualApps(), 'exact'), 'Pattern-only apps are marked');

    // A pattern-only app needs an explicit callback; messages are lang keys.
    foreach ([
        ['copilot', '', 'callback_required'],
        ['copilot', 'https://other.example/', 'callback_invalid'],
        ['gemini', '', null, str_repeat('n', 101), 'name_invalid'],
        ['nope', '', 'app_unknown'],
        ['chatgpt', 'https://chat.example/cb', 'app_unknown'],
    ] as $case) {
        try {
            OAuthBridge::createManualClient(1, $case[0], $case[1], $case[3] ?? '');
            $reason = null;
        } catch (InvalidArgumentException $e) {
            $reason = $e->getMessage();
        }
        check($case[4] ?? $case[2], $reason, 'Refusal for ' . $case[0]);
    }
    $client = OAuthBridge::createManualClient(1, 'copilot', ' https://copilot.example/x ', 'Mine');
    check('secret', $client['client_secret'], 'The secret is returned once');
    check([1, 'copilot', ['https://copilot.example/x'], 'Mine'], end($created), 'The callback is trimmed and passed explicitly');
    OAuthBridge::createManualClient(1, 'gemini', '', '');
    check([], end($created)[2], 'A blank callback leaves the choice to the package');

    // Clients are listed and deleted for their owner only.
    $clients[] = ['client_id' => 'foreign', 'user_id' => 2];
    check(['cid0', 'cid1'], array_column(OAuthBridge::manualClients(1), 'client_id'), 'Only own clients are listed');
    check(false, OAuthBridge::deleteManualClient(1, 'foreign'), 'Another manager client cannot be deleted');
    check(false, OAuthBridge::deleteManualClient(1, "bad id\n"), 'A malformed client id is refused');
    check(true, OAuthBridge::deleteManualClient(1, 'cid0'), 'An own client is deleted');

    // An older eOAuth2Server without the API: no errors, nothing shown.
    $services[Connections::class] = new class {
    };
    check(null, OAuthBridge::connections(1), 'A failing package is not reported as no connections');
    $services[ManualClients::class] = new class {
        public function forUser(int $userId): array
        {
            throw new RuntimeException('old schema');
        }
    };
    check(null, OAuthBridge::manualClients(1), 'A failing client list is reported, not shown as empty');

    // The page: hidden without OAuth, routes exist, strings live in lang/en.
    $view = (string)file_get_contents(__DIR__ . '/../../views/manager/tokens.blade.php');
    check(true, str_contains($view, "@if (\$oauth)\n<section"), 'The block is hidden without OAuth');
    check(true, str_contains($view, "@if (\$manualClients === null)"), 'A failed client lookup has its own notice');
    $chats = strpos($view, "{{ __('eMCP::global.connections.agent_title') }}");
    $create = strpos($view, 'Create a token');
    check(true, $chats !== false && $create !== false && $chats < $create, 'The address for chats comes first');
    check(true, str_contains($view, '@foreach ($chatAddresses as $address => $name)'), 'with the addresses OAuth knows');
    check(4, substr_count($view, '<span class="token" data-copy-source'), 'The address, a new token, a client ID and its secret are copied with one click');
    check(true, str_contains($view, "navigator.clipboard.writeText(source.textContent.trim().replace(/\\r\\n?/g, '\\n'))") && str_contains($view, 'getSelection().selectAllChildren(source)'),
        'Copy writes the text, or selects it where the clipboard is not available');
    $settingsView = (string)file_get_contents(__DIR__ . '/../../views/manager/settings.blade.php');
    check(true, str_contains($settingsView, "@if (\$tokensUrl !== '')"), 'No link to a tokens page that is switched off');
    check(2, substr_count($view, '<pre data-copy-source>'), 'So are the Claude Code and Codex snippets');
    check(true, str_contains($view, 'href="{{ $accessUrl }}"'), 'The tokens page links to OAuth access');
    $routes = (string)file_get_contents(__DIR__ . '/../../src/Http/mgrRoutes.php');
    check(true, str_contains($routes, "'/tokens/connections/{family}/revoke'") && str_contains($routes, "'[a-f0-9]{64}'"), 'The revoke route checks the family format');
    $lang = require __DIR__ . '/../../lang/en/global.php';
    foreach (['callback_required', 'callback_invalid', 'name_invalid', 'app_unknown', 'unavailable'] as $key) {
        check(true, isset($lang['connections']['errors'][$key]), 'Lang has the error ' . $key);
    }

    echo "OAuth connections checks passed.\n";
}
