<?php

declare(strict_types=1);

// Gateways of the compact server, the spend scope and the pieces that judge them, without a site.

namespace CompactFixtures {
    require getenv('EMCP_TEST_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

    use EvolutionCMS\eMCP\Contracts\ExecutesCode;
    use EvolutionCMS\eMCP\Contracts\SpendsMoney;
    use EvolutionCMS\eMCP\Contracts\WritesSite;
    use Laravel\Mcp\Server\Attributes\Name;
    use Laravel\Mcp\Server\Tool;

    #[Name('unit.read')]
    final class ReadTool extends Tool
    {
    }

    #[Name('unit.buy')]
    final class BuyTool extends Tool implements SpendsMoney
    {
    }

    #[Name('unit.maybe')]
    final class MaybeTool extends Tool implements WritesSite, SpendsMoney
    {
        public static function spends(array $arguments): bool
        {
            return $arguments['paid'] ?? false;
        }
    }

    #[Name('unit.code_and_spend')]
    final class CodeAndSpendTool extends Tool implements ExecutesCode, SpendsMoney
    {
    }
}

namespace {
    use CompactFixtures\BuyTool;
    use CompactFixtures\CodeAndSpendTool;
    use CompactFixtures\MaybeTool;
    use CompactFixtures\ReadTool;
    use EvolutionCMS\eMCP\Servers\CompactServer;
    use EvolutionCMS\eMCP\Servers\ContentServer;
    use EvolutionCMS\eMCP\Services\Compact\Catalog;
    use EvolutionCMS\eMCP\Services\Compact\InputValidator;
    use EvolutionCMS\eMCP\Services\Compact\ToolRanking;
    use EvolutionCMS\eMCP\Services\ScopePolicy;
    use EvolutionCMS\eMCP\Services\TokenService;
    use EvolutionCMS\eMCP\Services\ToolRegistry;
    use EvolutionCMS\eMCP\Support\GatewayCall;
    use Illuminate\Container\Container;

    if (!function_exists('config')) {
        function config(string $key, mixed $default = null): mixed
        {
            return $default;
        }
    }

    if (!function_exists('app')) {
        function app(?string $abstract = null): mixed
        {
            return $abstract === null ? Container::getInstance() : Container::getInstance()->make($abstract);
        }
    }

    function check(mixed $actual, mixed $expected, string $message): void
    {
        if ($actual !== $expected) {
            throw new RuntimeException($message . ': ' . json_encode($actual));
        }
    }

    $call = static fn(string $name, mixed $arguments = []): ?array => GatewayCall::effective(['method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]]);

    $order = static fn(array $words, array $meaning): array => array_keys(Catalog::fused($words, $meaning));
    check($order(['a', 'b'], []), ['a', 'b'], 'Without an index the words decide');
    check($order(['b'], ['a', 'b', 'c']), ['b', 'a', 'c'], 'Words and meaning add up');
    check($order(['new'], ['a', 'b']), ['new', 'a', 'b'], 'A tool that is not indexed yet is not pushed down by those that are');
    check(count($order([], array_map(strval(...), range(100, 160)))), 20, 'What is far from the query is no match');

    // The call inside a gateway is the one that is judged.
    check($call('evo.tools.write', ['name' => ' shop.save ', 'arguments' => ['id' => 1]]), ['name' => 'shop.save', 'arguments' => ['id' => 1], 'gateway' => 'evo.tools.write'], 'A gateway is opened');
    check($call('shop.save', ['name' => 'shop.delete']), ['name' => 'shop.save', 'arguments' => ['name' => 'shop.delete'], 'gateway' => null], 'A direct call stays as it is');
    check($call('evo.tools.search', ['name' => 'shop.delete'])['name'], 'evo.tools.search', 'The search is no gateway');
    check($call('evo.tools.read', ['name' => 'evo.tools.spend', 'arguments' => ['name' => 'shop.buy']])['name'], 'evo.tools.spend', 'A gateway in a gateway is not opened');
    foreach ([[], ['name' => ''], ['name' => ['x']], 'text', null] as $arguments) {
        check($call('evo.tools.spend', $arguments), ['name' => 'evo.tools.spend', 'arguments' => [], 'gateway' => 'evo.tools.spend'], 'A gateway that names nothing stands for itself');
    }
    check(GatewayCall::effective(['method' => 'tools/list']), null, 'Another method is no call');
    foreach (GatewayCall::CATEGORIES as $i => $upper) {
        foreach (GatewayCall::CATEGORIES as $j => $lower) {
            check(GatewayCall::covers($upper, $lower), $i >= $j, "{$upper} covers {$lower}");
        }
    }

    // Categories: the highest one decides, arguments included.
    $app = Container::getInstance();
    $app->instance('config', new class {
        public function get(string $key, mixed $default = null): mixed
        {
            return $default;
        }
    });
    $registry = new ToolRegistry();
    $app->instance(ToolRegistry::class, $registry);
    foreach ([ReadTool::class, BuyTool::class, MaybeTool::class, CodeAndSpendTool::class] as $class) {
        $registry->register(new class($class) implements \EvolutionCMS\eMCP\Contracts\ToolProvider {
            public function __construct(private readonly string $class)
            {
            }

            public function server(): string
            {
                return 'content';
            }

            public function tools(): array
            {
                return [$this->class];
            }
        });
    }
    check($registry->categories('unit.read'), ['read'], 'A plain tool reads');
    check($registry->categories('unit.buy'), ['spend'], 'Spending alone is no change of the site');
    check($registry->categories('unit.code_and_spend'), ['write', 'spend', 'code'], 'Categories add up');
    check([$registry->category('unit.maybe'), $registry->raisedCategory('unit.maybe')], ['write', 'spend'], 'A tool that sometimes spends says so');
    check($registry->category('unit.code_and_spend'), 'code', 'Code is the highest: a snippet can spend, a refund stores no code');
    check($registry->category('unit.maybe', ['paid' => true]), 'spend', 'And is a spend call when it does');
    // spends() has a bool return type, so a value it cannot return throws: that counts as spending.
    check($registry->category('unit.maybe', ['paid' => ['x']]), 'spend', 'When spends() fails the call counts as spending');
    check([$registry->category('evo.settings'), $registry->category('evo.settings', ['set' => ['a' => 1]])], ['read', 'write'], 'Settings: reading and changing');
    check($registry->category('evo.write.elements.save', ['type' => 'snippet', 'body' => 'return 1;']), 'code', 'A snippet is code');

    // Scopes: a sum, and `*` never covers spending.
    $policy = new ScopePolicy();
    check($policy->resolveToolScopes('unit.code_and_spend'), ['mcp:write', 'mcp:code', 'mcp:spend'], 'Every category asks for its scope');
    check($policy->resolveToolScopes('unit.read', [], 'evo.tools.spend'), ['mcp:spend'], 'A gateway asks for its own scope');
    check($policy->lacking(['mcp:write', 'mcp:code', 'mcp:spend'], ['*']), ['mcp:spend'], '`*` does not include the spend scope');
    check($policy->lacking(['mcp:write', 'mcp:spend'], ['*', 'mcp:spend']), [], 'Unless it is named as well');
    check($policy->lacking(['mcp:write', 'mcp:spend'], ['mcp:write', 'mcp:admin', 'mcp:destructive', 'mcp:code']), ['mcp:spend'], 'No other scope brings it');

    $normalized = (new TokenService())->normalizeScopes(['mcp:destructive', 'mcp:code', 'mcp:admin']);
    check(in_array('mcp:spend', $normalized, true), false, 'No scope adds the spend scope to a token');
    $normalized = (new TokenService())->normalizeScopes(['mcp:spend']);
    sort($normalized);
    check($normalized, ['mcp:call', 'mcp:read', 'mcp:spend'], 'The spend scope brings call and read, not write');
    check(in_array('mcp:spend', TokenService::DEFAULT_SCOPES, true), false, 'It is not preselected');

    // Arguments against the schema of the operation.
    $schema = ['type' => 'object', 'required' => ['id'], 'properties' => [
        'id' => ['type' => 'integer', 'minimum' => 1],
        'kind' => ['type' => ['string', 'null'], 'enum' => ['a', 'b', null]],
        'options' => ['type' => 'object', 'properties' => ['deep' => ['type' => 'object']]],
        'list' => ['type' => 'array', 'items' => ['type' => 'object']],
    ]];
    check(InputValidator::errors(['id' => 1, 'kind' => null, 'options' => ['deep' => []], 'list' => [[], ['a' => 1]]], $schema), [], 'Empty objects survive decoding');
    check(InputValidator::errors(['id' => 1, 'options' => [], 'list' => []], $schema), [], 'So do an empty object and an empty list next to each other');
    foreach ([[], ['id' => '1'], ['id' => 0], ['id' => 1, 'kind' => 'c'], ['id' => 1, 'options' => 'x'], ['id' => 1, 'list' => ['x']]] as $arguments) {
        check(InputValidator::errors($arguments, $schema) !== [], true, 'Refused: ' . json_encode($arguments));
    }
    check(InputValidator::errors([], ['type' => 'object']), [], 'A tool without parameters takes none');

    // Ranking: short and common words do not decide, plurals find the singular.
    $named = static fn(string $name, string $description): \Laravel\Mcp\Server\Tool => new class($name, $description) extends \Laravel\Mcp\Server\Tool {
        public function __construct(protected string $name, protected string $description)
        {
        }
    };
    $ranking = new ToolRanking([$named('shop.what_a_day', 'Of a by the for and what is.'), $named('shop.delivery.list', 'One row each.')]);
    check(array_column($ranking->search('what of the deliveries', 5)['tools'], 'name'), ['shop.delivery.list'], 'Search by a plural among common words');

    // A published mcp.php from before the compact server gets it next to its content server.
    $content = ['handle' => 'content', 'transport' => 'web', 'route' => '/mcp/content', 'class' => ContentServer::class, 'enabled' => true, 'auth' => 'none', 'extra_tools' => ['X'], 'security' => ['deny_tools' => ['a.*']]];
    check(CompactServer::configured([$content]), [$content, ['handle' => 'compact', 'class' => CompactServer::class, 'route' => '/mcp/compact', 'transport' => 'web', 'enabled' => true, 'auth' => 'none', 'security' => ['deny_tools' => ['a.*']]]], 'The compact entry is added');
    foreach ([
        'own entry' => [$content, ['handle' => 'compact', 'enabled' => false]],
        'own handle' => [$content, ['handle' => 'small', 'class' => CompactServer::class]],
        'content off' => [['enabled' => false] + $content],
        'stdio content' => [['transport' => 'local'] + $content],
        'no content' => [],
    ] as $case => $servers) {
        check(CompactServer::configured($servers), $servers, "Left as it is: {$case}");
    }
    check(CompactServer::configured(null), null, 'No servers, nothing to add');

    echo "Compact mode unit checks passed.\n";
}
