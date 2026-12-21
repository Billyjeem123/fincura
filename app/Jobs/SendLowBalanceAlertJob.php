<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Settings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendLowBalanceAlertJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public float $currentBalance
    ) {}

    public function handle(): void
    {
        $adminEmail = Settings::get('admin_alert_email');

        if (! is_string($adminEmail) || ! filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
            Log::error('Low balance alert email not sent: admin email is missing or invalid.');

            return;
        }

        $subject = 'URGENT: ZiiroPay Wallet Balance Is Running Low';

        $body = "Hello Admin,\n\n"
            . 'Your ZiiroPay USD wallet balance has dropped to $'
            . number_format($this->currentBalance, 2)
            . ".\nPlease fund the wallet immediately to avoid service disruptions.";

        Mail::raw($body, function ($message) use ($adminEmail, $subject): void {
            $message->to($adminEmail)->subject($subject);
        });
    }
}
