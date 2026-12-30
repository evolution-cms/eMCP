<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Services\Compact;

use Laravel\Mcp\Server\Tools\ToolSearch;

/**
 * Laravel MCP's ToolSearch as a ranking only: its execute-tools is not used, since it runs a tool
 * without a tools/call of its own, past the scopes, switches and audit of eMCP.
 */
final class ToolRanking extends ToolSearch
{
    private const STOP_WORDS = ['the', 'and', 'for', 'with', 'from', 'that', 'this', 'what', 'which', 'who', 'how', 'all', 'any', 'into', 'about', 'has', 'have', 'can', 'was', 'are'];

    public function __construct(iterable $tools)
    {
        parent::__construct($tools);
        // Its cap would drop matches silently; the number of results is limited by the caller.
        $this->maxOutputBytes = PHP_INT_MAX;
    }

    /**
     * Terms are matched as parts of words, so short words would match nearly every tool, and a
     * plural would miss the singular: "deliveries" is looked for as "deliver".
     */
    protected function terms(string $text): array
    {
        $terms = parent::terms($text);
        $kept = array_filter($terms, static fn(string $term): bool => preg_match('/\d/', $term) === 1
            || (mb_strlen($term) > 2 && !in_array($term, self::STOP_WORDS, true)));

        return array_values(array_unique(array_map(
            static fn(string $term): string => mb_strlen($term) > 4 ? (string)preg_replace('/(?:ies|(?<!s)s)$/', '', $term) : $term,
            $kept === [] ? $terms : $kept
        )));
    }
}
