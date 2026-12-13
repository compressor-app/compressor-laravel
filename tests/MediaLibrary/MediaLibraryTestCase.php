<?php

declare(strict_types=1);

namespace Compressor\Laravel\Tests\MediaLibrary;

use Compressor\Laravel\MediaLibrary\MediaLibrary;
use Compressor\Laravel\Tests\MediaLibrary\Models\Post;
use Compressor\Laravel\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\MediaLibraryServiceProvider;

abstract class MediaLibraryTestCase extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), MediaLibraryServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('media-library.disk_name', 'media');

        // The media library looks the disks up in the configuration. Storage::fake() takes them over.
        foreach (['media', 'thumbs'] as $disk) {
            $app['config']->set('filesystems.disks.'.$disk, ['driver' => 'local', 'root' => storage_path('framework/testing/disks/'.$disk)]);
        }
        $app['config']->set('compressor.media_library.enabled', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media');
        Storage::fake('thumbs');

        Schema::create('posts', function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
        });

        (require __DIR__.'/../../vendor/spatie/laravel-medialibrary/database/migrations/create_media_table.php.stub')->up();

        Post::$queued = false;
    }

    protected function tearDown(): void
    {
        MediaLibrary::compressWhen(null);

        parent::tearDown();
    }

    /**
     * A JPEG of 200 by 200 pixels. A lower quality gives a smaller file.
     */
    protected function jpeg(int $quality = 95): string
    {
        $image = imagecreatetruecolor(200, 200);

        for ($i = 0; $i < 200; $i += 4) {
            imagefilledrectangle($image, $i, 0, $i + 3, 199, imagecolorallocate($image, $i, 255 - $i, ($i * 7) % 255));
        }

        ob_start();
        imagejpeg($image, null, $quality);

        return (string) ob_get_clean();
    }

    protected function add(string $collection = 'photos', string $name = 'photo.jpg', ?string $contents = null): Media
    {
        return Post::create()
            ->addMediaFromString($contents ?? $this->jpeg())
            ->usingFileName($name)
            ->toMediaCollection($collection);
    }
}
