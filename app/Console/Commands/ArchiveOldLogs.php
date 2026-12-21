<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class ArchiveOldLogs extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'logs:archive';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Move old daily logs into the records folder';

    /**
     * Execute the console command.
     */
    // Inside your ArchiveOldLogs command handle() method
    public function handle()
    {
        $logPath = storage_path('logs');
        $recordPath = storage_path('logs/records');

        if (!file_exists($recordPath)) {
            mkdir($recordPath, 0755, true);
        }

        // This matches laravel-2026-04-18.log, payment-2026-04-18.log, etc.
        $today = date('Y-m-d');
        $files = glob("$logPath/*-*.log");

        foreach ($files as $file) {
            $filename = basename($file);

            // If the file is NOT from today, move it to records
            if (!str_contains($filename, $today)) {
                rename($file, $recordPath . '/' . $filename);
                $this->info("Moved to records: $filename");
            }
        }
    }
}
