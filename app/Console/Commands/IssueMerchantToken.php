<?php

namespace App\Console\Commands;

use App\Tenancy\MerchantTokens;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Console\Output\OutputInterface;

final class IssueMerchantToken extends Command
{
    protected $signature = 'billing:token:create {email} {name} {--ability=*}';

    protected $description = 'Issue a merchant-scoped API token and display its secret once';

    public function handle(MerchantTokens $tokens): int
    {
        $email = trim($this->argument('email'));
        $name = trim($this->argument('name'));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255 || $name === '' || mb_strlen($name) > 255) {
            $this->error('Provide an email address and a token name of 1 to 255 characters.');

            return self::FAILURE;
        }

        try {
            $token = $tokens->issue($email, $name, $this->option('ability'));
        } catch (ValidationException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Token ID: '.$token->accessToken->getKey().' (expires in 30 days)');
        $this->line('Copy the bearer token now. It cannot be retrieved later.');
        $this->output->writeln($token->plainTextToken, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
