<?php

namespace App\Console\Commands;

use App\Models\TransactionLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ScrubSensitiveTransactionPayloads extends Command
{
    protected $signature = 'security:scrub-transaction-pins {--dry-run : Report matching rows without modifying the database}';

    protected $description = 'Scrub plaintext user secrets (PINs, passwords, CVV, etc.) from historical transaction_logs.payload without touching provider_response';

    private const SEARCH_PATTERNS = [
        '"transaction_pin"',
        '"pin"',
        '"card_pin"',
        '"password"',
        '"cvv"',
        '"cvc"',
        '"secret_key"',
        '"private_key"',
    ];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $scanned = 0;
        $scrubbed = 0;

        $this->info(($dryRun ? '[DRY-RUN] ' : '') . 'Scanning transaction_logs.payload for sensitive user secrets...');

        DB::table('transaction_logs')
            ->select(['id', 'payload'])
            ->whereNotNull('payload')
            ->where(function ($query) {
                foreach (self::SEARCH_PATTERNS as $pattern) {
                    $query->orWhere('payload', 'like', '%' . $pattern . '%');
                }
            })
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($dryRun, &$scanned, &$scrubbed): void {
                foreach ($rows as $row) {
                    $scanned++;
                    $original = (string) $row->payload;
                    $sanitized = TransactionLog::stripSensitiveData($original);
                    $sanitizedStr = is_array($sanitized) ? json_encode($sanitized) : (string) $sanitized;

                    if ($sanitizedStr !== $original) {
                        $scrubbed++;
                        if (!$dryRun) {
                            DB::table('transaction_logs')
                                ->where('id', $row->id)
                                ->update(['payload' => $sanitizedStr]);
                        }
                    }
                }
            });

        $this->info("Scanned: {$scanned} | " . ($dryRun ? "Would scrub: {$scrubbed}" : "Scrubbed: {$scrubbed}"));

        return self::SUCCESS;
    }
}
