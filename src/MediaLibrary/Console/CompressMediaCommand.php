<?php

declare(strict_types=1);

namespace Compressor\Laravel\MediaLibrary\Console;

use Compressor\Laravel\MediaLibrary\Jobs\CompressMedia;
use Compressor\Laravel\MediaLibrary\MediaLibrary;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Queues the compression of the media items that are already there.
 */
class CompressMediaCommand extends Command
{
    protected $signature = 'compressor:media-library
        {--collection=* : Only the media items of these collections}
        {--model= : Only the media items of this model: a class name or a morph map alias}
        {--force : Also the files that were compressed before}
        {--dry-run : Count the files without queueing anything}';

    protected $description = 'Compress the files of the media library that are already stored';

    public function handle(MediaLibrary $mediaLibrary): int
    {
        try {
            $mediaLibrary->options();
        } catch (\InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $originals = $conversions = 0;

        $this->query($mediaLibrary)->lazyById()->each(function (Media $media) use ($mediaLibrary, $dryRun, &$originals, &$conversions): void {
            foreach ($this->files($media, $mediaLibrary) as $conversion) {
                $conversion === null ? $originals++ : $conversions++;

                if (! $dryRun) {
                    CompressMedia::forMedia($media, $conversion);
                }
            }
        });

        $this->components->info(sprintf(
            '%s %d %s and %d %s.',
            $dryRun ? 'Would queue' : 'Queued',
            $originals,
            $originals === 1 ? 'original' : 'originals',
            $conversions,
            $conversions === 1 ? 'conversion' : 'conversions',
        ));

        return self::SUCCESS;
    }

    /**
     * @return Builder<Media>
     */
    protected function query(MediaLibrary $mediaLibrary): Builder
    {
        $query = $mediaLibrary->model()::query();

        if ($collections = (array) $this->option('collection')) {
            $query->whereIn('collection_name', $collections);
        }

        if (is_string($model = $this->option('model')) && $model !== '') {
            $query->where('model_type', $this->morphType($model));
        }

        return $query;
    }

    /**
     * The files of a media item to compress: null stands for the original,
     * a string for the conversion of that name.
     *
     * @return array<int, string|null>
     */
    protected function files(Media $media, MediaLibrary $mediaLibrary): array
    {
        $names = [null, ...$media->getGeneratedConversions()->filter()->keys()->all()];

        return array_values(array_filter($names, function (?string $conversion) use ($media, $mediaLibrary): bool {
            if (! $mediaLibrary->compresses($media, $conversion)) {
                return false;
            }

            return $this->option('force') || $media->getCustomProperty(MediaLibrary::property($conversion)) === null;
        }));
    }

    /**
     * A class name as it is stored in the "model_type" column.
     */
    protected function morphType(string $model): string
    {
        $alias = array_search(ltrim($model, '\\'), Relation::morphMap(), true);

        return is_string($alias) ? $alias : ltrim($model, '\\');
    }
}
