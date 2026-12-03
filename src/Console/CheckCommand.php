<?php

declare(strict_types=1);

namespace Compressor\Laravel\Console;

use Compressor\Exception\CompressorException;
use Compressor\Laravel\Compressor;
use Illuminate\Console\Command;

class CheckCommand extends Command
{
    protected $signature = 'compressor:check';

    protected $description = 'Check the Compressor API key and show the quota and the webhook setup';

    public function handle(Compressor $compressor): int
    {
        try {
            $account = $compressor->account();
        } catch (CompressorException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info('The API key works.');

        $this->components->twoColumnDetail('API key', sprintf('%s (%s…)', $account->key['name'], $account->key['prefix']));
        $this->components->twoColumnDetail('Account', $account->account['id']);

        if ($account->quota !== null) {
            $this->components->twoColumnDetail('Quota used', sprintf(
                '%s of %s',
                $this->size((int) $account->quota['used']),
                $this->size((int) $account->quota['limit']),
            ));
        } else {
            $this->components->twoColumnDetail('Quota', 'Billed by usage');
        }

        if (isset($account->account['max_file_size'])) {
            $this->components->twoColumnDetail('Largest file', $this->size((int) $account->account['max_file_size']));
        }

        try {
            $this->components->twoColumnDetail('Webhook URL', $compressor->webhookUrl());
        } catch (\LogicException) {
            $this->components->twoColumnDetail('Webhook URL', '<fg=yellow>route disabled</>');
        }

        $this->components->twoColumnDetail(
            'Webhook signing secret',
            config('compressor.webhook.secret') ? 'set' : '<fg=yellow>not set (COMPRESSOR_WEBHOOK_SECRET)</>',
        );

        return self::SUCCESS;
    }

    /**
     * Bytes in a readable unit. Not Number::fileSize(), which needs the intl extension.
     */
    protected function size(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) $bytes;
        $unit = 0;

        while ($value >= 1000 && $unit < count($units) - 1) {
            $value /= 1000;
            $unit++;
        }

        return ($unit === 0 ? (string) $bytes : rtrim(rtrim(number_format($value, 1), '0'), '.')).' '.$units[$unit];
    }
}
