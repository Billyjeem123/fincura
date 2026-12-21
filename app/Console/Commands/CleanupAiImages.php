<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class CleanupAiImages extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'ai:cleanup-images';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Clean up old AI chat images to free up storage space';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $disk = Storage::disk('public');
        $directory = 'ai-uploads';

        if (!$disk->exists($directory)) {
            $this->info("Directory $directory does not exist.");
            Log::info("AI Cleanup: Directory does not exist.");
            return Command::SUCCESS;
        }

        $files = $disk->files($directory);
        $threshold = Carbon::now()->subDays(7);
        $deletedCount = 0;

        foreach ($files as $file) {
            $fullPath = storage_path('app/public/' . $file);

            if (!file_exists($fullPath)) {
                continue;
            }

            $lastModified = @filemtime($fullPath);
            if (!$lastModified) {
                Log::warning("AI Cleanup: Could not read filemtime", ['file' => $file]);
                continue;
            }

            $fileTime = Carbon::createFromTimestamp($lastModified);

            if ($fileTime->lessThan($threshold)) {
                try {
                    $disk->delete($file);
                    $deletedCount++;

                    Log::info("AI Cleanup: deleted file", ['file' => $file]);

                } catch (\Throwable $e) {
                    Log::error("AI Cleanup: failed to delete file", [
                        'file' => $file,
                        'error' => $e->getMessage()
                    ]);
                }
            }
        }

        $this->info("Cleanup complete. Deleted {$deletedCount} old images.");
        return Command::SUCCESS;
    }
}
