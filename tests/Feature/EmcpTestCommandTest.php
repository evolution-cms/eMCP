<?php

declare(strict_types=1);

/**
 * emcp:test end to end: the real command, controller, ContentServer, ToolRegistry,
 * SecurityPolicy and ManagerIdentity. Only the Evo models and evo() are stand-ins.
 */

namespace EvolutionCMS\Models {
    /** Filters rows the way the few Eloquent calls of eMCP need it. */
    final class FakeQuery
    {
        public function __construct(private array $rows)
        {
        }

        public function with(string $relation): self
        {
            return $this;
        }

        public function join(string ...$parts): self
        {
            return $this;
        }

        public function where(string $column, mixed $value): self
        {
            $this->rows = array_filter($this->rows, static fn(object $r): bool => ($r->$column ?? $r->attributes->$column ?? null) === $value);

            return $this;
        }

        public function whereHas(string $relation, callable $scope): self
        {
            $scope($this);

            return $this;
        }

        public function lazyById(int $size): iterable
        {
            yield from $this->rows;
        }

        public function find(int $id): ?object
        {
            return null;
        }

        public function pluck(string $column): \Illuminate\Support\Collection
        {
            return collect($this->rows)->pluck($column)->values();
        }
    }

    final class User
    {
        /** @var array<int, User>|null null: the table cannot be read */
        public static ?array $rows = [];

        public object $attributes;

        public function __construct(public int $id, public string $username, int $role, array $state = [])
        {
            $this->attributes = (object)($state + [
                'role' => $role, 'blocked' => 0, 'blockeduntil' => 0, 'blockedafter' => 0, 'fullname' => '', 'email' => '',
                'failedlogincount' => 0, 'lastlogin' => 0, 'logincount' => 0,
            ]);
        }

        public function getKey(): int
        {
            return $this->id;
        }

        public static function query(): FakeQuery
        {
            return new FakeQuery(self::$rows ?? throw new \RuntimeException('no such table: users'));
        }
    }

    final class UserRole
    {
        public static function query(): object
        {
            return new class {
                public function find(int $id): object
                {
                    return new class {
                        public function toArray(): array
                        {
                            return [];
                        }
                    };
                }
            };
        }
    }

    final class RolePermissions
    {
        /** @var array<int, object> */
        public static array $rows = [];

        public static function query(): FakeQuery
        {
            return new FakeQuery(self::$rows);
        }
    }

    final class MemberGroup
    {
        public static function query(): object
        {
            return new class {
                public function join(string ...$parts): self
                {
                    return $this;
                }

                public function where(string $column, mixed $value): self
                {
                    return $this;
                }

                public function pluck(string $column): \Illuminate\Support\Collection
                {
                    return collect();
                }
            };
        }
    }
}

namespace {
    use EvolutionCMS\eMCP\Console\Commands\eMcpTestCommand;
    use EvolutionCMS\eMCP\Contracts\RequiresPermission;
    use EvolutionCMS\eMCP\Contracts\ToolProvider;
    use EvolutionCMS\eMCP\Contracts\WritesSite;
    use EvolutionCMS\eMCP\Http\Controllers\McpManagerController;
    use EvolutionCMS\eMCP\LaravelMcp\McpServiceProvider;
    use EvolutionCMS\eMCP\Servers\ContentServer;
    use EvolutionCMS\eMCP\Services\ManagerIdentity;
    use EvolutionCMS\eMCP\Services\ScopePolicy;
    use EvolutionCMS\eMCP\Services\ToolRegistry;
    use EvolutionCMS\Models\RolePermissions;
    use EvolutionCMS\Models\User;
    use Illuminate\Config\Repository;
    use Illuminate\Container\Container;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\Facade;
    use Illuminate\Support\Str;
    use Laravel\Mcp\Response;
    use Laravel\Mcp\Server;
    use Laravel\Mcp\Server\Attributes\Description;
    use Laravel\Mcp\Server\Attributes\Name;
    use Laravel\Mcp\Server\Registrar;
    use Laravel\Mcp\Server\Tool;
    use Laravel\Mcp\Server\Tools\ToolSearch;
    use Symfony\Component\Console\Input\ArgvInput;
    use Symfony\Component\Console\Output\BufferedOutput;

    if (!function_exists('evo')) {
        function evo(): object
        {
            return new class {
                public function isLoggedIn(string $context = 'mgr'): bool
                {
                    return !empty($_SESSION['mgrValidated']);
                }

                public function hasPermission(string $permission, string $context = 'mgr'): bool
                {
                    return !empty($_SESSION['mgrPermissions'][$permission]);
                }

                public function getLoginUserID(string $context = 'mgr'): int
                {
                    return (int)($_SESSION['mgrInternalKey'] ?? 0);
                }

                public function getConfig(string $key): string
                {
                    return '';
                }

                public function getContext(): string
                {
                    return 'web';
                }

                public function setContext(string $context): void
                {
                }
            };
        }
    }

    if (!function_exists('app')) {
        function app(?string $abstract = null, array $parameters = []): mixed
        {
            $app = \Illuminate\Container\Container::getInstance();

            return $abstract === null ? $app : $app->make($abstract, $parameters);
        }
    }

    if (!function_exists('now')) {
        function now(): \Illuminate\Support\Carbon
        {
            return \Illuminate\Support\Carbon::now();
        }
    }

    if (!function_exists('response')) {
        function response(string $content = '', int $status = 200, array $headers = []): \Illuminate\Http\Response
        {
            return new \Illuminate\Http\Response($content, $status, $headers);
        }
    }

    if (!function_exists('config')) {
        function config(?string $key = null, mixed $default = null): mixed
        {
            return $key === null ? app('config') : app('config')->get($key, $default);
        }
    }

    require (getenv('EMCP_TEST_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php');

    if (!class_exists(Repository::class)) {
        /** illuminate/config is not a package dependency. */
        eval('namespace Illuminate\Config; class Repository implements \ArrayAccess {
            public function __construct(private array $items = []) {}
            public function get($key, $default = null) { return data_get($this->items, $key, $default); }
            public function set($key, $value = null): void { data_set($this->items, $key, $value); }
            public function has($key): bool { return data_get($this->items, $key) !== null; }
            public function offsetExists(mixed $o): bool { return $this->has($o); }
            public function offsetGet(mixed $o): mixed { return $this->get($o); }
            public function offsetSet(mixed $o, mixed $v): void { $this->set($o, $v); }
            public function offsetUnset(mixed $o): void { $this->set($o, null); }
        }');
    }

    #[Name('shop.orders')]
    #[Description('Orders of the shop.')]
    final class ShopOrdersTool extends Tool implements RequiresPermission
    {
        public static function permission(): string|array
        {
            return 'shop';
        }
    }

    #[Name('own.read')]
    #[Description('Reads.')]
    final class OwnReadTool extends Tool
    {
    }

    #[Name('own.save')]
    #[Description('Writes.')]
    final class OwnSaveTool extends Tool implements WritesSite
    {
        public function handle(): Response
        {
            return Response::text('saved');
        }
    }

    #[Name('own.grouped')]
    #[Description('Writes, in a group.')]
    final class OwnGroupedTool extends Tool implements WritesSite
    {
    }

    #[Description('Writes, under a name only running it tells.')]
    final class OwnDynamicTool extends Tool implements WritesSite
    {
        public function name(): string
        {
            return 'own.dynamic';
        }

        public function handle(): Response
        {
            return Response::text('late');
        }
    }

    /** Another package's own server: nothing of it goes through ToolRegistry::register(). */
    class OwnServer extends Server
    {
        protected array $tools = [
            OwnReadTool::class,
            OwnSaveTool::class,
            ToolSearch::class => [ShopOrdersTool::class, OwnGroupedTool::class],
        ];

        protected function boot(): void
        {
            $this->tools[] = new OwnDynamicTool();
        }
    }

    final class ShopTools implements ToolProvider
    {
        public function server(): string
        {
            return 'content';
        }

        public function tools(): array
        {
            return [ShopOrdersTool::class];
        }
    }

    final class ConsoleApp extends Container
    {
        public function runningUnitTests(): bool
        {
            return true;
        }

        public function runningInConsole(): bool
        {
            return true;
        }
    }

    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    /** @return array{0: int, 1: string, 2: array<int, array{mixed, mixed}>} exit code, output, [actor, context] per request */
    function emcpTest(string ...$arguments): array
    {
        $app = site();
        $requests = [];
        $app->bind(McpManagerController::class, static function ($app) use (&$requests) {
            $controller = $app->build(McpManagerController::class);

            return static function (Request $request, string $server) use ($controller, &$requests) {
                $requests[] = [$request->attributes->get('emcp.actor_user_id'), $request->attributes->get('emcp.context')];

                return $controller($request, $server);
            };
        });

        $command = new eMcpTestCommand();
        $command->setLaravel($app);
        $output = new BufferedOutput();
        $code = $command->run(new ArgvInput(['artisan', ...$arguments]), $output);

        return [$code, $output->fetch(), $requests];
    }

    /** What the server answers over HTTP. */
    function rpc(ConsoleApp $app, string $server, string $method, array $params = [], ?array $scopes = null): array
    {
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object)$params]);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
        if ($scopes !== null) {
            $request->attributes->set(\EvolutionCMS\eMCP\Support\JsonRpcPayload::GRANTED_SCOPES, $scopes);
        }
        $response = $app->build(McpManagerController::class)($request, $server);

        return [$response->getStatusCode(), json_decode((string)$response->getContent(), true)];
    }

    /** @param array<string, mixed> $security */
    function site(array $security = []): ConsoleApp
    {
        $app = new ConsoleApp();
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $app->instance('config', new Repository([
            'app' => ['debug' => false],
            'mcp' => ['servers' => [['handle' => 'content', 'transport' => 'web', 'class' => ContentServer::class, 'enabled' => true],
                ['handle' => 'own', 'transport' => 'web', 'class' => OwnServer::class, 'enabled' => true]]],
            'cms' => ['settings' => ['eMCP' => ['acl' => ['permission' => 'emcp'], 'security' => $security + ['allow_servers' => ['*']]]]],
        ]));
        $app->instance('log', new class {
            public function __call(string $method, array $arguments): mixed
            {
                return $this;
            }
        });
        $app->instance('validator', new \Illuminate\Validation\Factory(
            new \Illuminate\Translation\Translator(new \Illuminate\Translation\ArrayLoader(), 'en')
        ));
        $app->singleton(ToolRegistry::class);
        $app->make(ToolRegistry::class)->register(new ShopTools());

        return $app;
    }

    // ramsey/uuid is not a package dependency.
    Str::createUuidsUsing(static fn(): string => '00000000-0000-4000-8000-000000000000');

    $grant = static fn(int $role, string ...$permissions): array => array_map(
        static fn(string $permission): object => (object)['role_id' => $role, 'permission' => $permission],
        $permissions
    );
    RolePermissions::$rows = [...$grant(1, 'emcp', 'shop'), ...$grant(2, 'emcp'), ...$grant(3, 'shop'), ...$grant(4, 'emcp', 'shop')];
    $yesterday = time() - 86400;
    User::$rows = [
        new User(1, 'blocked', 1, ['blocked' => 1]),
        new User(2, 'expired', 1, ['blockedafter' => $yesterday]),
        new User(3, 'paused', 1, ['blockeduntil' => time() + 86400]),
        new User(4, 'admin', 1, ['blockeduntil' => $yesterday, 'blockedafter' => time() + 86400]),
        new User(5, 'editor', 2),
        new User(6, 'no-mcp', 3),
        new User(7, 'shopkeeper', 4),
    ];
    $_SESSION = ['kept' => 1];

    // A tool behind a permission is found, as the first administrator who may act now.
    [$code, $output, $requests] = emcpTest('--expect-tool=shop.orders');
    check($code === 0 && str_contains($output, 'Listing tools as: admin'), "Default run must pass as admin:\n{$output}");
    check(str_contains($output, 'shop.orders'), 'The contributed tool must be listed');
    check($requests !== [] && array_unique($requests, SORT_REGULAR) === [[4, 'cli']], 'Every request must name the manager and the CLI for the audit log');
    check($_SESSION === ['kept' => 1], 'The identity must not outlive the command');

    // --user: what that manager would get.
    [$code, $output] = emcpTest('--user=shopkeeper', '--expect-tool=shop.orders');
    check($code === 0, "A manager with both permissions sees the tool:\n{$output}");
    [$code, $output] = emcpTest('--user=editor', '--expect-tool=shop.orders');
    check($code === 1 && str_contains($output, 'does not contain required tools: shop.orders'), "A manager without the tool's permission does not:\n{$output}");
    [$code, $output, $requests] = emcpTest('--user=no-mcp', '--expect-tool=shop.orders');
    check($code === 1 && $requests === [] && str_contains($output, '[emcp] permission is missing'), "The API would refuse this manager:\n{$output}");
    foreach (['nobody', 'blocked', 'expired', 'paused'] as $name) {
        [$code, $output, $requests] = emcpTest('--user=' . $name);
        check($code === 1 && $requests === [] && str_contains($output, "User [{$name}]"), "{$name} must be refused:\n{$output}");
    }
    foreach ([['--user='], ['--user']] as $arguments) {
        [$code, $output, $requests] = emcpTest(...$arguments);
        check($code === 1 && $requests === [] && str_contains($output, 'needs a manager username'), "An empty --user must not mean the administrator:\n{$output}");
    }

    // Without an administrator, or a readable database, the protocol is still checked, and it says what is missing.
    User::$rows = [new User(5, 'editor', 2)];
    [$code, $output] = emcpTest();
    check($code === 0 && str_contains($output, 'No active administrator found'), "The checks must run without a manager:\n{$output}");
    [$code] = emcpTest('--expect-tool=shop.orders');
    check($code === 1, 'Without a manager a permitted tool stays hidden');
    User::$rows = null;
    [$code, $output] = emcpTest();
    check($code === 0 && str_contains($output, 'no such table: users'), "A database failure must not stop the protocol checks:\n{$output}");
    [$code] = emcpTest('--user=admin');
    check($code === 1, 'A named manager who cannot be read is a failure');

    // Another package's own server is under the same switches, permissions and scopes.
    $_SESSION = [];
    $names = static fn(array $answer): array => array_column($answer[1]['result']['tools'], 'name');
    $app = site();
    check($names(rpc($app, 'own', 'tools/list')) === ['own.read'], 'Write tools are off and nobody is signed in: ' . json_encode($names(rpc($app, 'own', 'tools/list'))));
    check(rpc($app, 'own', 'tools/call', ['name' => 'own.save'])[0] === 403, 'A declared write tool is refused by the policy');
    check(isset(rpc($app, 'own', 'tools/call', ['name' => 'own.dynamic'])[1]['error']), 'A tool known only at runtime is not there to call');
    check((new ScopePolicy())->resolveToolScopes('own.save') === ['mcp:write'], 'A declared write tool needs the write scope');
    $app = site(['enable_write_tools' => true]);
    check($names(rpc($app, 'own', 'tools/list')) === ['own.read', 'own.save', 'own.grouped', 'own.dynamic'], 'Write tools are listed when on, the grouped one directly: ' . json_encode($names(rpc($app, 'own', 'tools/list'))));
    $saved = rpc($app, 'own', 'tools/call', ['name' => 'own.save']);
    check(($saved[1]['result']['content'][0]['text'] ?? '') === 'saved', 'And run: ' . json_encode($saved));

    // A fresh registry each time: no earlier request may have taught it the runtime tool.
    $late = static fn(array $scopes): array => rpc(site(['enable_write_tools' => true]), 'own', 'tools/call', ['name' => 'own.dynamic'], $scopes);
    [$status, $answer] = $late(['mcp:read', 'mcp:call']);
    check($status === 403 && str_contains(json_encode($answer), 'scope_denied'), 'A write tool added in boot() needs the write scope: ' . json_encode($answer));
    foreach ([['mcp:call', 'mcp:write'], ['*']] as $scopes) {
        [$status, $answer] = $late($scopes);
        check($status === 200 && ($answer['result']['content'][0]['text'] ?? '') === 'late', 'And runs with it: ' . json_encode($answer));
    }

    // Over stdio the server is built by mcp:start, without the controller.
    foreach ([[false, ['own.read']], [true, ['own.read', 'own.save', 'own.grouped']]] as [$on, $expected]) {
        $app = site(['enable_write_tools' => $on]);
        $app['config']->set('mcp.servers', [['handle' => 'own-local', 'transport' => 'local', 'class' => OwnServer::class, 'enabled' => true]]);
        $app->singleton(Registrar::class);
        $provider = new McpServiceProvider($app);
        (new ReflectionMethod($provider, 'registerRoutesFromRegistry'))->invoke($provider);
        $server = $app->make(OwnServer::class, ['transport' => new Laravel\Mcp\Server\Transport\StdioTransport()]);
        $listed = $server->createContext()->tools()->map(static fn(Tool $tool): string => $tool->name())->all();
        check($listed === $expected, 'The switch holds for a local server: ' . json_encode($listed));
    }

    // evo.write.* follow the switch in both positions.
    $writes = static fn(array $security): int => count(preg_grep('/^evo\.write\./', $names(rpc(site($security), 'content', 'tools/list'))));
    check($writes([]) === 0 && $writes(['enable_write_tools' => true]) === 5, 'All five canonical write tools are listed only while the switch is on');

    // The same check guards tokens and OAuth.
    $identity = new ManagerIdentity();
    check($identity->refusalReason(new User(1, 'a', 1, ['blockedafter' => $yesterday])) === 'user_access_expired', 'An expired account may not act');
    check($identity->refusalReason(new User(1, 'a', 1)) === null, 'No end date means no limit');

    echo "emcp:test command checks passed.\n";
}
