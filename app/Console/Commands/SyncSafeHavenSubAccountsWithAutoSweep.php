<?php

namespace App\Console\Commands;

use App\Models\VirtualAccount;
use App\Services\SafeHavenApiService;
use Illuminate\Console\Command;

class SyncSafeHavenSubAccountsWithAutoSweep extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'safehaven:sync';


    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sync SafeHaven sub-accounts and update their configuration via API.';


    /**
     * Execute the console command.
     */
    public function handle()
    {
        $safeHaven = new SafeHavenApiService();

        $accounts = VirtualAccount::where('provider', 'safehaven')->get();

        foreach ($accounts as $account) {
            $raw = is_array($account->raw_response)
                ? $account->raw_response
                : json_decode($account->raw_response, true);

            if (!empty($raw['_id'])) {
                $safeHaven->updateSubAccount($raw['_id']);
            }
        }
    }
}
