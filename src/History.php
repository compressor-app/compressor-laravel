<?php

declare(strict_types=1);

namespace Compressor\Laravel;

use Compressor\Laravel\Events\FileRestored;
use Compressor\Laravel\Models\Compression;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Support\Facades\Schema;

/**
 * Remembers what was compressed, in the table "compressor_files": the sizes
 * before and after, failures, and where the original of a file is kept.
 *
 * It is what the savings shown to users are read from, and what makes a
 * file restorable. Without the table (the migration has not run), or with
 * "compressor.history.enabled" off, nothing is recorded and no originals
 * are kept: compression itself works the same.
 */
class History
{
    protected bool $available = false;

    public function __construct(
        protected Repository $config,
        protected Factory $filesystems,
        protected Dispatcher $events,
    ) {}

    /**
     * Whether compressions are recorded.
     */
    public function enabled(): bool
    {
        if (! $this->config->get('compressor.history.enabled', true)) {
            return false;
        }

        // Only a table that is there is remembered: one that is missing may be migrated in at any time.
        return $this->available = $this->available || (bool) rescue(
            fn (): bool => Schema::connection($this->config->get('compressor.history.connection') ?: null)->hasTable('compressor_files'),
            false,
            false,
        );
    }

    /**
     * Whether the original of a file is kept before compression replaces it.
     */
    public function keepsOriginals(): bool
    {
        return $this->enabled() && (bool) $this->config->get('compressor.originals.keep', true);
    }

    /**
     * What is recorded about a file, or null.
     */
    public function find(string $disk, string $path): ?Compression
    {
        if (! $this->enabled()) {
            return null;
        }

        return Compression::query()->where('disk', $disk)->where('path', $path)->first();
    }

    /**
     * What is recorded about several files of a disk, keyed by path.
     *
     * @param  array<int, string>  $paths
     * @return array<string, Compression>
     */
    public function findMany(string $disk, array $paths): array
    {
        if ($paths === [] || ! $this->enabled()) {
            return [];
        }

        return Compression::query()->where('disk', $disk)->whereIn('path', $paths)->get()->keyBy('path')->all();
    }

    /**
     * A job for the file was put on the queue.
     */
    public function queued(string $disk, string $path): void
    {
        $this->write(function () use ($disk, $path): void {
            $record = $this->find($disk, $path) ?? new Compression(['disk' => $disk, 'path' => $path]);

            $record->fill(['status' => Compression::QUEUED, 'error' => null])->save();
        });
    }

    /**
     * Compressing the file failed.
     */
    public function failed(string $disk, string $path, ?\Throwable $exception): void
    {
        $this->write(function () use ($disk, $path, $exception): void {
            $record = $this->find($disk, $path) ?? new Compression(['disk' => $disk, 'path' => $path]);

            $record->fill([
                'status' => Compression::FAILED,
                'error' => $exception === null ? null : mb_substr($exception->getMessage(), 0, 1000),
            ])->save();
        });
    }

    /**
     * Keeps the file as it is now, before compression replaces it. A file
     * that is itself the result of an earlier compression is not kept: its
     * original is there already.
     *
     * @internal
     */
    public function keepOriginal(string $disk, string $path): void
    {
        if (! $this->keepsOriginals()) {
            return;
        }

        $this->write(function () use ($disk, $path): void {
            $source = $this->filesystems->disk($disk);
            $record = $this->find($disk, $path);

            if ($record !== null && $this->originalMatches($record, $source->size($path))) {
                return;
            }

            $stream = $source->readStream($path);

            if (! is_resource($stream)) {
                return;
            }

            [$originalDisk, $originalPath] = $this->originalLocation($disk, $path);

            try {
                $this->filesystems->disk($originalDisk)->writeStream($originalPath, $stream);
            } finally {
                if (is_resource($stream)) { // @phpstan-ignore function.alreadyNarrowedType
                    fclose($stream);
                }
            }

            $record ??= new Compression(['disk' => $disk, 'path' => $path, 'status' => Compression::QUEUED]);

            $record->fill([
                'original_disk' => $originalDisk,
                'original_path' => $originalPath,
                'original_size' => $source->size($path),
                'size' => null,
                'saved' => 0,
            ])->save();
        });
    }

    /**
     * A file was compressed.
     *
     * @internal
     */
    public function record(CompressedFile $file): void
    {
        $this->write(function () use ($file): void {
            $record = $this->find($file->disk, $file->path) ?? new Compression(['disk' => $file->disk, 'path' => $file->path]);

            $size = $this->filesystems->disk($file->disk)->size($file->path);
            $before = $record->original_disk !== null && $record->original_size !== null
                ? (int) $record->original_size
                : $size + $file->savedBytes();

            $record->fill([
                'status' => $before > $size ? Compression::COMPRESSED : Compression::UNCHANGED,
                'original_size' => $before,
                'size' => $size,
                'saved' => max(0, $before - $size),
                'job_id' => $file->job->id,
                'error' => null,
                'compressed_at' => now(),
            ])->save();

            // The result went to a new path (another format): what was recorded for the source is done with.
            if (! $file->replacedOriginal() && ($file->sourceDisk !== $file->disk || $file->sourcePath !== $file->path)) {
                Compression::query()
                    ->where('disk', $file->sourceDisk)
                    ->where('path', $file->sourcePath)
                    ->where('status', Compression::QUEUED)
                    ->delete();
            }
        });
    }

    /**
     * Puts a compressed file back to the original that was kept.
     *
     * @return bool False when there is no original, or the file changed since it was compressed.
     */
    public function restore(Compression $record): bool
    {
        if (! $record->hasOriginal()) {
            return false;
        }

        $target = $this->filesystems->disk($record->disk);
        $originals = $this->filesystems->disk((string) $record->original_disk);

        if (! $target->exists($record->path) || $target->size($record->path) !== $record->size || ! $originals->exists((string) $record->original_path)) {
            return false;
        }

        $stream = $originals->readStream((string) $record->original_path);

        if (! is_resource($stream)) {
            return false;
        }

        try {
            $options = rescue(fn (): array => ['visibility' => $target->getVisibility($record->path)], [], false);
            $target->writeStream($record->path, $stream, $options);
        } finally {
            if (is_resource($stream)) { // @phpstan-ignore function.alreadyNarrowedType
                fclose($stream);
            }
        }

        $originals->delete((string) $record->original_path);

        $size = $target->size($record->path);

        $record->fill([
            'status' => Compression::RESTORED,
            'size' => $size,
            'saved' => 0,
            'original_disk' => null,
            'original_path' => null,
        ])->save();

        $this->events->dispatch(new FileRestored($record->disk, $record->path, $size));

        return true;
    }

    /**
     * Forgets a file: its record, and the original kept for it.
     */
    public function forget(Compression $record): void
    {
        if ($record->original_disk !== null && $record->original_path !== null) {
            rescue(fn () => $this->filesystems->disk($record->original_disk)->delete($record->original_path), null, false);
        }

        $record->delete();
    }

    /**
     * The savings of all compressed files.
     *
     * @return array{files: int, before: int, after: int, saved: int, percent: int, originals: int}
     */
    public function totals(): array
    {
        $empty = ['files' => 0, 'before' => 0, 'after' => 0, 'saved' => 0, 'percent' => 0, 'originals' => 0];

        if (! $this->enabled()) {
            return $empty;
        }

        $row = Compression::query()->compressed()
            ->selectRaw('count(*) as files, coalesce(sum(original_size), 0) as before_bytes, coalesce(sum(size), 0) as after_bytes, coalesce(sum(saved), 0) as saved_bytes, count(original_path) as originals')
            ->toBase()
            ->first();

        if ($row === null) {
            return $empty;
        }

        $before = (int) $row->before_bytes;
        $saved = (int) $row->saved_bytes;

        return [
            'files' => (int) $row->files,
            'before' => $before,
            'after' => (int) $row->after_bytes,
            'saved' => $saved,
            'percent' => $before > 0 ? (int) round($saved / $before * 100) : 0,
            'originals' => (int) $row->originals,
        ];
    }

    /**
     * Whether the original kept for the record belongs to the file as it is now.
     */
    protected function originalMatches(Compression $record, int $currentSize): bool
    {
        return $record->hasOriginal()
            && $record->size === $currentSize
            && $this->filesystems->disk((string) $record->original_disk)->exists((string) $record->original_path);
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function originalLocation(string $disk, string $path): array
    {
        return [
            (string) $this->config->get('compressor.originals.disk', 'local'),
            trim((string) $this->config->get('compressor.originals.path', 'compressor/originals'), '/').'/'.$disk.'/'.ltrim($path, '/'),
        ];
    }

    /**
     * The history never stands in the way of compression: a failure to
     * write it is reported, and the file is compressed all the same.
     */
    protected function write(\Closure $callback): void
    {
        if (! $this->enabled()) {
            return;
        }

        try {
            $callback();
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
