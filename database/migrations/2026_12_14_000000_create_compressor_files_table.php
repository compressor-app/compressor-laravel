<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('compressor.history.connection') ?: null;
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('compressor_files', function (Blueprint $table): void {
            $table->id();
            $table->string('disk', 64);
            $table->string('path', 512);
            $table->string('status', 16)->index();
            $table->unsignedBigInteger('original_size')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->unsignedBigInteger('saved')->default(0);
            $table->string('job_id')->nullable();
            $table->text('error')->nullable();
            $table->string('original_disk', 64)->nullable();
            $table->string('original_path', 600)->nullable();
            $table->timestamp('compressed_at')->nullable()->index();

            // Who the file belongs to, where an application has owners: a team, a tenant.
            $table->string('owner_type')->nullable();
            $table->string('owner_id', 64)->nullable();
            $table->timestamps();

            $table->unique(['disk', 'path']);
            $table->index(['owner_type', 'owner_id']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('compressor_files');
    }
};
