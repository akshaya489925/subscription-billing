<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Laravel\Sanctum\PersonalAccessToken;

final class RevokeMerchantToken extends Command
{
    protected $signature = 'billing:token:revoke {id}';

    protected $description = 'Revoke a merchant API token by its numeric ID';

    public function handle(): int
    {
        $id = filter_var($this->argument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($id === false || ! PersonalAccessToken::query()->whereKey($id)->whereNotNull('merchant_id')->delete()) {
            $this->error('No merchant token matches that ID.');

            return self::FAILURE;
        }

        $this->info('Merchant token revoked.');

        return self::SUCCESS;
    }
}
