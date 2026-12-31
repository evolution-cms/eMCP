<?php

declare(strict_types=1);

// Search of operations by meaning, with an embedder made up for the test.

require getenv('EMCP_TEST_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use EvolutionCMS\eMCP\Services\Compact\ToolVectors;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Name('unit.refund')]
#[Description('Return a payment')]
final class RefundFixture extends Tool
{
}

#[Name('unit.page')]
#[Description('Read a page')]
final class PageFixture extends Tool
{
}

#[Name('unit.new')]
#[Description('Added after the index was made')]
final class NewFixture extends Tool
{
}

/** Two directions: money and pages. */
final class FakeEmbedder
{
    public array $sent = [];
    public bool $down = false;

    public function __construct(public string $model = 'fake')
    {
    }

    public function getDriver(): string
    {
        return 'test';
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function embed(string $text): array
    {
        return $this->embedBatch([$text])[0];
    }

    public function embedBatch(array $texts): array
    {
        array_push($this->sent, ...$texts);
        if ($this->down) {
            throw new RuntimeException('no answer');
        }

        return array_map(static fn(string $text): array => preg_match('/payment|гроші/u', $text) ? [3.0, 0.1] : [0.1, 3.0], $texts);
    }
}

function check(mixed $actual, mixed $expected, string $message): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($message . ': ' . json_encode($actual, JSON_UNESCAPED_UNICODE));
    }
}

$log = new class {
    public array $lines = [];

    public function channel(string $name): self
    {
        return $this;
    }

    public function warning(string $line): void
    {
        $this->lines[] = $line;
    }
};
$container = new Container();
Container::setInstance($container);
$container->instance('cache', new class {
    private array $values = [];

    public function get(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    public function put(string $key, mixed $value, int $seconds): void
    {
        $this->values[$key] = $value;
    }
});
$container->instance('log', $log);
Facade::setFacadeApplication($container);

$folder = sys_get_temp_dir() . '/emcp-vectors-' . bin2hex(random_bytes(4));
$file = $folder . '/deep/tool-vectors.json';
$embedder = new FakeEmbedder();
$asked = [];
$vectors = static function () use ($file, &$embedder, &$asked): ToolVectors {
    return new ToolVectors($file, static function (bool $query) use (&$embedder, &$asked): ?object {
        $asked[] = $query;

        return $embedder;
    });
};
$tools = ['unit.page' => new PageFixture(), 'unit.refund' => new RefundFixture()];

try {
    check($vectors()->rank('гроші', $tools), [], 'Without an index the search goes on by words');
    check($asked, [], 'and asks no embedder');

    check($vectors()->build($tools), ['total' => 2, 'embedded' => 2], 'Every tool is embedded once');
    check($vectors()->build($tools), ['total' => 2, 'embedded' => 0], 'A second run has nothing to do');
    check($vectors()->build([...array_values($tools), new NewFixture()]), ['total' => 3, 'embedded' => 1], 'Only what is new is embedded');
    check($vectors()->build($tools), ['total' => 2, 'embedded' => 0], 'A tool that is gone leaves the index');
    check(count(json_decode((string)file_get_contents($file), true)['vectors']), 2, 'The index holds the tools of today');

    $embedder->sent = $asked = [];
    check($vectors()->rank('повернути гроші', $tools), ['unit.refund', 'unit.page'], 'The closest tool comes first');
    check($embedder->sent, ['повернути гроші'], 'A search embeds its query only');
    check($asked, [true], 'with the short limits of a query');
    check($vectors()->rank('гроші', ['unit.page' => new PageFixture()]), ['unit.page'], 'Only the tools given are ranked: the caller may use no other');
    check($vectors()->rank('гроші', $tools + ['unit.new' => new NewFixture()]), ['unit.refund', 'unit.page'], 'A tool without a vector is left to the words');

    $embedder = new FakeEmbedder('another');
    check($vectors()->rank('гроші', $tools), [], 'Vectors of two models are not compared');
    check($vectors()->build($tools), ['total' => 2, 'embedded' => 2], 'Another model makes the index anew');

    $embedder->down = true;
    $embedder->sent = [];
    check($vectors()->rank('гроші', $tools), [], 'An embedder that fails leaves the search by words');
    check($vectors()->rank('гроші', $tools), [], 'and is left alone');
    check(count($embedder->sent), 1, 'for the next minute');
    check(count($log->lines), 1, 'with one line in the log');

    $embedder = null;
    check($vectors()->build($tools), null, 'Without an embedder there is no index to make');
    file_put_contents($file, '{broken');
    check($vectors()->rank('гроші', $tools), [], 'A broken index is no index');
    $vectors()->clear();
    check(is_file($file), false, 'The index can be removed');
    check(ToolVectors::embedder(true), null, 'Without aEvoAST there is no embedder');
} finally {
    @unlink($file);
    @rmdir(dirname($file));
    @rmdir($folder);
}

echo "Tool vectors passed.\n";
