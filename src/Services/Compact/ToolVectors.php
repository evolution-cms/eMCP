<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Services\Compact;

use Closure;
use Elcreator\aEvoAST\Embeddings\EmbedderFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * Search of operations by meaning, with the embedder of elcreator/aevoast when that package is
 * installed. The vectors of the tools are made ahead by `emcp:search:index`; a search embeds only
 * its query. Whatever is missing or fails, the search by words goes on alone.
 */
final class ToolVectors
{
    private const BATCH = 16;

    /** Seconds a query may wait: a local model that was unloaded needs a few to load again. */
    private const QUERY_TIMEOUT = 10;

    /** Seconds without another try after the embedder failed. */
    private const PAUSE = 60;

    /** @var array{model: string, vectors: array<string, array{0: string, 1: string}>}|null hash of the text and packed vector by tool name */
    private ?array $index = null;

    /**
     * @param  Closure(bool $query): ?object  $embedder  an aEvoAST embedder, for a query or for the index; null when there is none to use
     */
    public function __construct(private readonly string $file, private readonly Closure $embedder)
    {
    }

    /** The embedder the site configured for aEvoAST, null without that package. */
    public static function embedder(bool $query): ?object
    {
        if (!class_exists(EmbedderFactory::class)) {
            return null;
        }
        $config = (array)config('aevoast', []);
        $embedder = EmbedderFactory::make(($query ? ['request' => ['timeout' => self::QUERY_TIMEOUT, 'retries' => 0]] : []) + $config);

        // Before 0.2.5 a query could hold the request for minutes when the embedder does not answer.
        if (!property_exists($embedder, 'timeout')) {
            return null;
        }

        // What an agent searches for is the site's own business, as its code is.
        return EmbedderFactory::mayEmbedLocal($embedder, $config) ? $embedder : null;
    }

    /**
     * Embed the tools that have no vector yet and forget those that are gone.
     *
     * @param  iterable<Tool>  $tools
     * @param  (Closure(int, int): void)|null  $progress
     * @return array{total: int, embedded: int}|null null when there is no embedder to use
     */
    public function build(iterable $tools, ?Closure $progress = null): ?array
    {
        $embedder = ($this->embedder)(false);
        if ($embedder === null) {
            return null;
        }

        $texts = [];
        foreach ($tools as $tool) {
            $texts[$tool->name()] ??= self::text($tool);
        }
        $index = $this->index();
        $known = $index['model'] === self::model($embedder) ? array_intersect_key($index['vectors'], $texts) : [];
        $missing = array_filter($texts, static fn(string $text, string $name): bool => ($known[$name][0] ?? '') !== hash('xxh128', $text), ARRAY_FILTER_USE_BOTH);
        $done = 0;
        foreach (array_chunk($missing, self::BATCH, true) as $batch) {
            $vectors = array_values($embedder->embedBatch(array_values($batch)));
            foreach (array_keys($batch) as $i => $name) {
                $known[$name] = [hash('xxh128', $batch[$name]), base64_encode(pack('g*', ...self::unit($vectors[$i] ?? [])))];
            }
            $done += count($batch);
            // Kept after each batch, so an interrupted run goes on where it stopped.
            $this->store(['model' => self::model($embedder), 'vectors' => $known]);
            $progress?->__invoke($done, count($missing));
        }
        $this->store(['model' => self::model($embedder), 'vectors' => $known]);

        return ['total' => count($texts), 'embedded' => count($missing)];
    }

    public function clear(): void
    {
        @unlink($this->file);
        $this->index = null;
    }

    /**
     * Names of the tools that have a vector by how close they are to the query, the closest first;
     * empty when the search has to do without.
     *
     * @param  array<string, Tool>  $tools
     * @return list<string>
     */
    public function rank(string $query, array $tools): array
    {
        if ($this->index()['vectors'] === []) {
            return [];
        }

        try {
            $paused = 'emcp.tool_vectors.paused';
            if (Cache::get($paused)) {
                return [];
            }
            $embedder = ($this->embedder)(true);
            if ($embedder === null || self::model($embedder) !== $this->index()['model']) {
                return [];
            }
            try {
                $target = self::unit($embedder->embed($query));
            } catch (Throwable $e) {
                Cache::put($paused, true, self::PAUSE);
                throw $e;
            }

            $scores = [];
            foreach (array_keys($tools) as $name) {
                // Also when the description changed since: it is still about the same thing.
                $vector = $this->index()['vectors'][$name][1] ?? null;
                if ($vector === null) {
                    continue;
                }
                $vector = array_values((array)unpack('g*', (string)base64_decode($vector)));
                if (count($vector) === count($target)) {
                    $scores[$name] = array_sum(array_map(static fn(float $a, float $b): float => $a * $b, $vector, $target));
                }
            }
            arsort($scores);

            return array_keys($scores);
        } catch (Throwable $e) {
            Log::channel('emcp')->warning('Search of operations by meaning is off for a minute: ' . $e->getMessage());

            return [];
        }
    }

    private static function text(Tool $tool): string
    {
        return mb_substr(str_replace(['.', '_'], ' ', $tool->name()) . ': ' . $tool->description(), 0, 2000);
    }

    private static function model(object $embedder): string
    {
        return $embedder->getDriver() . ':' . $embedder->getModel();
    }

    /**
     * @param  array<int, float|int>  $vector
     * @return array<int, float>
     */
    private static function unit(array $vector): array
    {
        $length = sqrt(array_sum(array_map(static fn(float|int $x): float => (float)$x * $x, $vector)));
        if ($length <= 0.0) {
            throw new \RuntimeException('The embedder returned an empty vector.');
        }

        return array_map(static fn(float|int $x): float => $x / $length, array_values($vector));
    }

    /** @return array{model: string, vectors: array<string, array{0: string, 1: string}>} */
    private function index(): array
    {
        if ($this->index === null) {
            $stored = is_file($this->file) ? json_decode((string)@file_get_contents($this->file), true) : null;
            $this->index = is_array($stored) && is_string($stored['model'] ?? null) && is_array($stored['vectors'] ?? null)
                ? $stored : ['model' => '', 'vectors' => []];
        }

        return $this->index;
    }

    /** @param  array{model: string, vectors: array<string, array{0: string, 1: string}>}  $index */
    private function store(array $index): void
    {
        $folder = dirname($this->file);
        $temporary = $this->file . '.' . bin2hex(random_bytes(4));
        if ((!is_dir($folder) && !@mkdir($folder, 0775, true) && !is_dir($folder))
            || @file_put_contents($temporary, (string)json_encode($index)) === false || !@rename($temporary, $this->file)
        ) {
            @unlink($temporary);
            throw new \RuntimeException("Could not write [{$this->file}].");
        }
        $this->index = $index;
    }
}
