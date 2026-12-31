<?php

namespace App\Console\Commands;

use App\Domain\Operations\PlatformRegistry;
use App\Domain\Operations\ServerOptionEditor;
use App\Domain\Operations\ServerOptions;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

final class InitializeServerOwner extends Command
{
    protected $signature = 'trademinator:owner-init {user-uuid}';

    protected $description = 'Set the first verified Server owner on an installation without owners';

    public function handle(PlatformRegistry $registry): int
    {
        $state = $registry->snapshot(true);
        if (ServerOptionEditor::owners(ServerOptions::open($state['server_options']))) {
            $this->error('An owner already exists. Use Server settings.');

            return self::FAILURE;
        }
        try {
            $registry->updateServerOption('OWNER_UUID', $this->argument('user-uuid'), false, $state['revision'], null);
        } catch (ValidationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info('Initial owner saved.');

        return self::SUCCESS;
    }
}
