<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Console\Commands;

use EvolutionCMS\eMCP\Services\Compact\Catalog;
use EvolutionCMS\eMCP\Services\Compact\ToolVectors;
use Illuminate\Console\Command;
use Throwable;

class eMcpSearchIndexCommand extends Command
{
    protected $signature = 'emcp:search:index
        {--clear : Remove the index: evo.tools.search goes back to words only}';

    protected $description = 'Let evo.tools.search of the compact server find operations by meaning (needs elcreator/aevoast)';

    public function handle(ToolVectors $vectors): int
    {
        if ((bool)$this->option('clear')) {
            $vectors->clear();
            $this->info('The search index is removed.');

            return self::SUCCESS;
        }

        try {
            $result = $vectors->build(Catalog::everyTool(), fn(int $done, int $total) => $this->line("{$done} / {$total}"));
        } catch (Throwable $e) {
            $this->error('The index is not complete: ' . $e->getMessage());

            return self::FAILURE;
        }
        if ($result === null) {
            $this->error('There is no embedder to use. Install elcreator/aevoast 0.2.5 or newer and set it up in config/aevoast.php; a remote one also needs AST_ALLOW_REMOTE_LOCAL=true.');

            return self::FAILURE;
        }
        $this->info("Indexed {$result['total']} operations, {$result['embedded']} of them new or changed.");

        return self::SUCCESS;
    }
}
