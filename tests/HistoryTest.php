<?php

declare(strict_types=1);

namespace Compressor\Laravel\Tests;

use Compressor\Exception\InternalServerException;
use Compressor\Laravel\Events\FileRestored;
use Compressor\Laravel\Facades\Compressor;
use Compressor\Laravel\Models\Compression;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class HistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('s3');
        Storage::fake('local');
    }

    public function test_a_compression_is_recorded_with_the_sizes_before_and_after(): void
    {
        Storage::disk('s3')->put('photos/1.jpg', str_repeat('a', 1000));
        Compressor::fake([['contents' => str_repeat('s', 400)]]);

        Compressor::disk('s3')->compress('photos/1.jpg');

        $record = Compressor::disk('s3')->history('photos/1.jpg');

        $this->assertSame(Compression::COMPRESSED, $record->status);
        $this->assertSame([1000, 400, 600, 60], [$record->original_size, $record->size, $record->saved, $record->percent()]);
        $this->assertNotNull($record->compressed_at);
        $this->assertSame(
            ['files' => 1, 'before' => 1000, 'after' => 400, 'saved' => 600, 'percent' => 60, 'originals' => 1],
            Compressor::history()->totals(),
        );
    }

    public function test_the_original_is_kept_and_can_be_restored(): void
    {
        Event::fake([FileRestored::class]);
        Storage::disk('s3')->put('photos/1.jpg', str_repeat('a', 1000), 'public');
        Compressor::fake([['contents' => 'small']]);

        Compressor::disk('s3')->compress('photos/1.jpg');

        Storage::disk('local')->assertExists('compressor/originals/s3/photos/1.jpg');
        $this->assertTrue(Compressor::disk('s3')->history('photos/1.jpg')->hasOriginal());

        $this->assertTrue(Compressor::disk('s3')->restore('photos/1.jpg'));

        $this->assertSame(str_repeat('a', 1000), Storage::disk('s3')->get('photos/1.jpg'));
        $this->assertSame('public', Storage::disk('s3')->getVisibility('photos/1.jpg'));
        Storage::disk('local')->assertMissing('compressor/originals/s3/photos/1.jpg');

        $record = Compressor::disk('s3')->history('photos/1.jpg');
        $this->assertSame([Compression::RESTORED, 1000, 0], [$record->status, $record->size, $record->saved]);
        $this->assertSame(0, Compressor::history()->totals()['files']);

        Event::assertDispatched(FileRestored::class, fn (FileRestored $event) => $event->path === 'photos/1.jpg' && $event->size === 1000);

        $this->assertFalse(Compressor::disk('s3')->restore('photos/1.jpg'));
    }

    public function test_a_restore_works_when_the_media_library_is_installed_but_not_used(): void
    {
        Storage::disk('s3')->put('1.jpg', str_repeat('a', 1000));
        Compressor::fake([['contents' => 'small']]);
        Compressor::disk('s3')->compress('1.jpg');

        // The package of the media library is there, its table is not.
        $this->assertTrue(Compressor::disk('s3')->restore('1.jpg'));
        $this->assertSame(1000, Storage::disk('s3')->size('1.jpg'));
    }

    public function test_compressing_again_keeps_the_first_original(): void
    {
        Storage::disk('s3')->put('1.jpg', str_repeat('a', 1000));
        Compressor::fake([['contents' => str_repeat('s', 400)], ['contents' => str_repeat('s', 300)]]);

        Compressor::disk('s3')->compress('1.jpg');
        Compressor::disk('s3')->compress('1.jpg');

        $record = Compressor::disk('s3')->history('1.jpg');

        $this->assertSame([1000, 300, 700], [$record->original_size, $record->size, $record->saved]);
        $this->assertSame(str_repeat('a', 1000), Storage::disk('local')->get('compressor/originals/s3/1.jpg'));
        $this->assertSame(1, Compression::count());
    }

    public function test_a_file_that_was_replaced_is_not_restored_over(): void
    {
        Storage::disk('s3')->put('1.jpg', str_repeat('a', 1000));
        Compressor::fake([['contents' => 'small']]);
        Compressor::disk('s3')->compress('1.jpg');

        Storage::disk('s3')->put('1.jpg', 'a new upload under the same name');

        $this->assertFalse(Compressor::disk('s3')->restore('1.jpg'));
        $this->assertSame('a new upload under the same name', Storage::disk('s3')->get('1.jpg'));
    }

    public function test_a_replaced_file_gets_a_new_original_when_it_is_compressed(): void
    {
        Storage::disk('s3')->put('1.jpg', str_repeat('a', 1000));
        Compressor::fake([['contents' => 'small'], ['contents' => 'tiny']]);
        Compressor::disk('s3')->compress('1.jpg');

        Storage::disk('s3')->put('1.jpg', str_repeat('b', 500));
        Compressor::disk('s3')->compress('1.jpg');

        $this->assertSame(str_repeat('b', 500), Storage::disk('local')->get('compressor/originals/s3/1.jpg'));
        $this->assertSame([500, 4], [Compressor::disk('s3')->history('1.jpg')->original_size, Compressor::disk('s3')->history('1.jpg')->size]);
    }

    public function test_a_result_that_is_not_smaller_is_recorded_as_unchanged(): void
    {
        Storage::disk('s3')->put('1.jpg', 'tiny');
        Compressor::fake([['contents' => 'not smaller at all']]);

        Compressor::disk('s3')->compress('1.jpg');

        $record = Compressor::disk('s3')->history('1.jpg');

        $this->assertSame([Compression::UNCHANGED, 0], [$record->status, $record->saved]);
        $this->assertFalse($record->hasOriginal());
        Storage::disk('local')->assertMissing('compressor/originals/s3/1.jpg');
    }

    public function test_queued_and_failed_files_are_recorded(): void
    {
        Queue::fake();
        Storage::disk('s3')->put('1.jpg', 'bytes');

        Compressor::disk('s3')->queue('1.jpg');
        $this->assertSame(Compression::QUEUED, Compressor::disk('s3')->history('1.jpg')->status);

        Compressor::fake([new InternalServerException('The API is down.', 500)]);

        try {
            Compressor::disk('s3')->compress('1.jpg');
            $this->fail('Nothing was thrown.');
        } catch (InternalServerException) {
        }

        $record = Compressor::disk('s3')->history('1.jpg');
        $this->assertSame(Compression::FAILED, $record->status);
        $this->assertStringContainsString('The API is down.', (string) $record->error);
    }

    public function test_a_file_gets_the_current_owner_and_keeps_it(): void
    {
        Schema::create('teams', fn (Blueprint $table) => $table->id());
        $first = Team::create();
        $second = Team::create();

        Queue::fake();
        Storage::disk('s3')->put('1.jpg', str_repeat('a', 1000));
        Storage::disk('s3')->put('2.jpg', str_repeat('a', 1000));

        Compressor::history()->resolveOwnerUsing(fn () => $first);
        Compressor::disk('s3')->queue('1.jpg');

        // The job runs later, where there is no current owner; another request has another one.
        Compressor::history()->resolveOwnerUsing(null);
        Compressor::fake([['contents' => str_repeat('s', 400)], ['contents' => str_repeat('s', 100)]]);
        Compressor::disk('s3')->compress('1.jpg');

        Compressor::history()->resolveOwnerUsing(fn () => $second);
        Compressor::disk('s3')->compress('2.jpg');
        Compressor::disk('s3')->compress('1.jpg');

        $this->assertTrue(Compressor::disk('s3')->history('1.jpg')->isOwnedBy($first));
        $this->assertTrue(Compressor::disk('s3')->history('1.jpg')->owner->is($first));
        $this->assertTrue(Compressor::disk('s3')->history('2.jpg')->isOwnedBy($second));

        $this->assertSame(['1.jpg'], Compression::query()->ownedBy($first)->pluck('path')->all());
        $this->assertSame(900, Compressor::history()->totals($second)['saved']);
        $this->assertSame(2, Compressor::history()->totals()['files']);
    }

    public function test_a_file_compressed_without_an_owner_has_none(): void
    {
        Storage::disk('s3')->put('1.jpg', str_repeat('a', 1000));
        Compressor::fake([['contents' => 'small']]);

        Compressor::disk('s3')->compress('1.jpg');

        $this->assertFalse(Compressor::disk('s3')->history('1.jpg')->hasOwner());
    }

    public function test_originals_are_not_kept_when_that_is_turned_off(): void
    {
        config(['compressor.originals.keep' => false]);
        Storage::disk('s3')->put('1.jpg', str_repeat('a', 1000));
        Compressor::fake([['contents' => 'small']]);

        Compressor::disk('s3')->compress('1.jpg');

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(995, Compressor::disk('s3')->history('1.jpg')->saved);
        $this->assertFalse(Compressor::disk('s3')->restore('1.jpg'));
    }

    public function test_nothing_is_recorded_when_the_history_is_off(): void
    {
        config(['compressor.history.enabled' => false]);
        Storage::disk('s3')->put('1.jpg', str_repeat('a', 1000));
        Compressor::fake([['contents' => 'small']]);

        Compressor::disk('s3')->compress('1.jpg');

        $this->assertSame('small', Storage::disk('s3')->get('1.jpg'));
        $this->assertNull(Compressor::disk('s3')->history('1.jpg'));
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, Compression::count());
    }

    public function test_prune_forgets_files_that_are_gone_and_can_delete_the_originals(): void
    {
        Storage::disk('s3')->put('gone.jpg', str_repeat('a', 1000));
        Storage::disk('s3')->put('here.jpg', str_repeat('a', 1000));
        Compressor::fake([['contents' => 'small'], ['contents' => 'small']]);
        Compressor::disk('s3')->compress('gone.jpg');
        Compressor::disk('s3')->compress('here.jpg');

        Storage::disk('s3')->delete('gone.jpg');

        $this->artisan('compressor:prune')->assertSuccessful();

        $this->assertNull(Compressor::disk('s3')->history('gone.jpg'));
        Storage::disk('local')->assertMissing('compressor/originals/s3/gone.jpg');
        Storage::disk('local')->assertExists('compressor/originals/s3/here.jpg');

        $this->artisan('compressor:prune', ['--originals' => true])->assertSuccessful();

        Storage::disk('local')->assertMissing('compressor/originals/s3/here.jpg');
        $this->assertFalse(Compressor::disk('s3')->history('here.jpg')->hasOriginal());
        $this->assertSame(995, Compressor::disk('s3')->history('here.jpg')->saved);
    }
}

class Team extends Model
{
    public $timestamps = false;

    protected $guarded = [];
}
