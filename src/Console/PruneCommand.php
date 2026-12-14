<?php

declare(strict_types=1);

namespace Compressor\Laravel\Console;

use Compressor\Laravel\History;
use Compressor\Laravel\Models\Compression;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PruneCommand extends Command
{
    protected $signature = 'compressor:prune
        {--originals : Delete every kept original as well. The files can then no longer be restored}';

    protected $description = 'Forget compressed files that are no longer on their disk, and delete the originals kept for them';

    public function handle(History $history): int
    {
        if (! $history->enabled()) {
            $this->components->warn('The history is off, or its table is missing: run "php artisan migrate".');

            return self::SUCCESS;
        }

        $forgotten = $originals = 0;

        Compression::query()->lazyById()->each(function (Compression $record) use ($history, &$forgotten, &$originals): void {
            if (! Storage::disk($record->disk)->exists($record->path)) {
                $history->forget($record);
                $forgotten++;

                return;
            }

            if ($this->option('originals') && $record->original_disk !== null && $record->original_path !== null) {
                Storage::disk($record->original_disk)->delete($record->original_path);
                $record->fill(['original_disk' => null, 'original_path' => null])->save();
                $originals++;
            }
        });

        $this->components->info(sprintf(
            '%d %s forgotten%s.',
            $forgotten,
            $forgotten === 1 ? 'file that is gone was' : 'files that are gone were',
            $this->option('originals') ? sprintf(', %d kept %s deleted', $originals, $originals === 1 ? 'original' : 'originals') : '',
        ));

        return self::SUCCESS;
    }
}
