<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;

class IssueTokenCommand extends Command
{
    protected $signature = 'webhook-hub:issue-token
        {tenant : Tenant ID or name}
        {--name=cli : Token name}';

    protected $description = 'Issue a Sanctum API token for a tenant and print it once';

    public function handle(): int
    {
        $argument = (string) $this->argument('tenant');

        $tenant = ctype_digit($argument)
            ? Tenant::query()->find((int) $argument)
            : Tenant::query()->where('name', $argument)->first();

        if ($tenant === null) {
            $this->error('Tenant not found.');

            return self::FAILURE;
        }

        $name = (string) $this->option('name');
        $token = $tenant->createToken($name !== '' ? $name : 'cli');

        $this->line($token->plainTextToken);

        return self::SUCCESS;
    }
}
