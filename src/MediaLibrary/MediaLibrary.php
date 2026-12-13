<?php

declare(strict_types=1);

namespace Compressor\Laravel\MediaLibrary;

use Illuminate\Contracts\Config\Repository;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * The settings of the spatie/laravel-medialibrary support: which files are
 * compressed, and how. Read from the "media_library" section of
 * config/compressor.php.
 */
class MediaLibrary
{
    /** The custom property of a media item that records what was compressed. */
    public const PROPERTY = 'compressor';

    /** @var (\Closure(Media, string|null): bool)|null */
    protected static ?\Closure $filter = null;

    public function __construct(protected Repository $config) {}

    /**
     * Decides per file whether it is compressed, on top of the settings. The
     * closure receives the media item and the name of the conversion, or null
     * for the original. Pass null to remove it.
     *
     * @param  (\Closure(Media, string|null): bool)|null  $filter
     */
    public static function compressWhen(?\Closure $filter): void
    {
        static::$filter = $filter;
    }

    /**
     * Whether files are compressed as they are added.
     */
    public function enabled(): bool
    {
        return (bool) $this->get('enabled', false);
    }

    /**
     * Whether the settings allow this file to be compressed.
     *
     * @param  string|null  $conversion  The name of the conversion, or null for the original.
     */
    public function compresses(Media $media, ?string $conversion = null): bool
    {
        if (! $this->get($conversion === null ? 'originals' : 'conversions', true)) {
            return false;
        }

        $only = (array) $this->get('collections', []);

        if ($only !== [] && ! in_array($media->collection_name, $only, true)) {
            return false;
        }

        if (in_array($media->collection_name, (array) $this->get('except_collections', []), true)) {
            return false;
        }

        return static::$filter === null || (static::$filter)($media, $conversion);
    }

    /**
     * The settings of the API for every file of the media library.
     *
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException When they convert files to another format.
     */
    public function options(): array
    {
        $options = (array) $this->get('options', []);

        foreach ($options as $type => $settings) {
            if (is_array($settings) && isset($settings['output']['format'])) {
                throw new \InvalidArgumentException(sprintf(
                    'The option "%s.output.format" cannot be used with the media library: a media item keeps its file name. '
                    .'Convert to another format with a conversion of the media library instead.',
                    $type,
                ));
            }
        }

        return $options;
    }

    /**
     * Seconds the original waits for its conversions before it is compressed.
     */
    public function waitForConversions(): int
    {
        return max(0, (int) $this->get('wait_for_conversions', 120));
    }

    /**
     * The media model of the application.
     *
     * @return class-string<Media>
     */
    public function model(): string
    {
        /** @var class-string<Media> */
        return $this->config->get('media-library.media_model', Media::class);
    }

    /**
     * The custom property that records the bytes saved on a file.
     */
    public static function property(?string $conversion = null): string
    {
        return self::PROPERTY.'.'.($conversion === null ? 'original' : 'conversions.'.$conversion);
    }

    protected function get(string $key, mixed $default = null): mixed
    {
        return $this->config->get('compressor.media_library.'.$key, $default);
    }
}
