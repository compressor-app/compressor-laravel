# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.2.0](https://github.com/compressor-app/compressor-laravel/compare/v0.1.0...v0.2.0) (2026-12-13)


### Features

* compress the files of spatie/laravel-medialibrary as they are added ([ddd7b1f](https://github.com/compressor-app/compressor-laravel/commit/ddd7b1f2c7367b8681cce3ad7a83a02ab7ca136b))

## [0.1.0] - 2026-12-07

### Added

- `Compressor` facade over the PHP SDK: `upload` (also for uploaded files from a request), `fetch`, `jobs`, `account` and `client`.
- `Compressor::disk()->compress()` and `->queue()` for files on a filesystem disk, with the `CompressFile` job and the `FileCompressed` and `FileCompressionFailed` events.
- Webhook route with signature verification and duplicate detection, and the `WebhookReceived`, `CompressionCompleted` and `CompressionFailed` events.
- `Compressor::fake()` with assertions for tests.
- `compressor:check` Artisan command and a section in `php artisan about`.
- Laravel 12 and 13.
