<?php

declare(strict_types=1);

namespace Compressor\Laravel\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What the package knows about one file on a disk: whether it was
 * compressed, the sizes before and after, and where its original is kept.
 *
 * @property int $id
 * @property string $disk
 * @property string $path
 * @property string $status
 * @property int|null $original_size
 * @property int|null $size
 * @property int $saved
 * @property string|null $job_id
 * @property string|null $error
 * @property string|null $original_disk
 * @property string|null $original_path
 * @property Carbon|null $compressed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Compression extends Model
{
    /** Waiting in the queue. */
    public const QUEUED = 'queued';

    /** Replaced by a smaller file. */
    public const COMPRESSED = 'compressed';

    /** The result was not smaller, so the file was left as it is. */
    public const UNCHANGED = 'unchanged';

    public const FAILED = 'failed';

    /** Put back to the original that was kept. */
    public const RESTORED = 'restored';

    protected $table = 'compressor_files';

    protected $guarded = [];

    protected $casts = [
        'original_size' => 'integer',
        'size' => 'integer',
        'saved' => 'integer',
        'compressed_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('compressor.history.connection') ?: parent::getConnectionName();
    }

    /**
     * Share of the original size that was saved, in percent.
     */
    public function percent(): int
    {
        return $this->original_size > 0 ? (int) round($this->saved / $this->original_size * 100) : 0;
    }

    public function isCompressed(): bool
    {
        return $this->status === self::COMPRESSED;
    }

    /**
     * Whether the original is kept, so that the file can be restored.
     */
    public function hasOriginal(): bool
    {
        return $this->isCompressed() && $this->original_disk !== null && $this->original_path !== null;
    }

    /**
     * The name of the file, without its folders.
     */
    public function name(): string
    {
        return basename($this->path);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeCompressed(Builder $query): Builder
    {
        return $query->where('status', self::COMPRESSED);
    }
}
