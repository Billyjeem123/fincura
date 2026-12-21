<?php

namespace App\Jobs;

use App\Models\Kyc;
use App\Models\User;
use App\Models\VirtualAccount;
use App\Services\KoraPayService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CreateKoraPayVirtualAccountJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [30, 120, 300];

    public function __construct(
        public readonly User $user,
        public readonly ?string $bvn = null,
        public readonly ?string $nin = null
    ) {
    }

    public function handle(KoraPayService $koraPayService): void
    {
        // Idempotent guard: do not create duplicate KoraPay virtual accounts
        $exists = VirtualAccount::where('user_id', $this->user->id)
            ->where('provider', 'korapay')
            ->exists();

        if ($exists) {
            return;
        }

        $bvn = $this->bvn;
        $nin = $this->nin;

        if (!$bvn) {
            $kyc = Kyc::where('user_id', $this->user->id)->latest()->first();
            $bvn = $kyc?->bvn ?? $kyc?->bvn_number ?? null;
            $nin = $nin ?? $kyc?->nin ?? null;
        }

        if (!$bvn) {
            Log::channel('korapay')->warning('Skipped KoraPay VBA provisioning: missing verified BVN', [
                'user_id' => $this->user->id,
            ]);
            return;
        }

        $fullName = trim(($this->user->first_name ?? '') . ' ' . ($this->user->last_name ?? '')) ?: $this->user->email;
        $accountReference = 'FNC-VBA-' . $this->user->id . '-' . strtoupper(Str::random(6));

        $result = $koraPayService->createVirtualBankAccount([
            'account_name'      => $fullName,
            'account_reference' => $accountReference,
            'customer_name'     => $fullName,
            'customer_email'    => $this->user->email,
            'bvn'               => $bvn,
            'nin'               => $nin,
        ]);

        if (!$result['status'] || empty($result['data']['account_number'])) {
            Log::channel('korapay')->error('KoraPay VBA creation failed', [
                'user_id' => $this->user->id,
                'message' => $result['message'] ?? 'Unknown error',
            ]);
            throw new \RuntimeException('KoraPay VBA creation failed: ' . ($result['message'] ?? 'Unknown error'));
        }

        $data = $result['data'];

        VirtualAccount::updateOrCreate(
            [
                'user_id'  => $this->user->id,
                'provider' => 'korapay',
            ],
            [
                'account_number'    => $data['account_number'],
                'account_name'      => $data['account_name'] ?? $fullName,
                'bank_name'         => $data['bank_name'] ?? 'KoraPay Bank',
                'bank_code'         => $data['bank_code'] ?? $koraPayService->getConfiguredVbaBankCode(),
                'account_reference' => $data['account_reference'] ?? $accountReference,
                'status'            => $data['account_status'] ?? 'active',
            ]
        );
    }
}
