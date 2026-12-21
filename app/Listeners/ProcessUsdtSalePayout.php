<?php
namespace App\Listeners;

use App\Events\UsdtSoldEvent;
use App\Helpers\UsdtLogger;
use App\Models\Settings;
use App\Services\SafeHavenApiService;
use App\Services\SafeHavenSettlementService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Throwable;

class ProcessUsdtSalePayout implements ShouldQueue
{
    /**
     * Specify queue name if needed (optional)
     */
    public $queue = 'payouts';

    public function __construct(
        private readonly SafeHavenApiService $safeHavenService
    ) {}

    public function handle(UsdtSoldEvent $event): void
    {
        $user = $event->user;
        $userVa = $user->provider_virtual_accounts()
            ->where('provider', 'safehaven')
            ->whereNotNull('account_number')
            ->first()
            ?? $user->virtual_accounts()->first();
        $userVirtualAccount = $userVa?->account_number;
        $masterAccount = Settings::get('safehaven_fee_absorption_account');

        UsdtLogger::log('[USDT-SALE-PAYOUT] Processing SafeHaven payout transfer', [
            'user_id' => $user->id,
            'amount'  => $event->payoutAmount,
            'reference' => $event->reference
        ]);

        if (empty($userVirtualAccount)) {
            UsdtLogger::error('[USDT-SALE-PAYOUT] User virtual account number not found', ['user_id' => $user->id]);
            return;
        }

        if (empty($masterAccount)) {
            UsdtLogger::error('[USDT-SALE-PAYOUT] Master funding account not configured in settings');
            return;
        }

        try {
            // 1. Perform Name Enquiry to get SafeHaven Session ID
            $nameEnquiry = retry(3, function () use ($userVirtualAccount) {
                $res = $this->safeHavenService->nameEnquiry($userVirtualAccount, '090286');
                if (!$res || empty($res['data']['sessionId'])) {
                    throw new \Exception("Name enquiry failed or missing sessionId");
                }
                return $res;
            }, 500);

            $sessionId = $nameEnquiry['data']['sessionId'];

            // 2. Execute Transfer from Master Pool Account to User's SafeHaven Virtual Account
            $transferParams = [
                'session_id'           => $sessionId,
                'debit_account_number' => $masterAccount,
                'account_number'       => $userVirtualAccount,
                'bank_code'            => '090286',
                'amount'               => (string) $event->payoutAmount,
                'narration'            => "USDT Sale Payout - Txn #" . $event->reference,
                'payment_reference'    => 'PAYOUT-' . $event->reference,
                'save_beneficiary'     => false,
            ];

            $response = retry(3, function () use ($transferParams) {
                $res = $this->safeHavenService->executeTransfer($transferParams);

                $statusCode = $res['statusCode'] ?? null;
                $responseCode = $res['responseCode'] ?? ($res['data']['responseCode'] ?? null);

                if (!$res || $statusCode != 200 || $responseCode === '96') {
                    $msg = $res['message'] ?? $res['data']['responseMessage'] ?? 'SafeHaven lock or session conflict';
                    throw new \Exception("SafeHaven Transfer Failed: {$msg}");
                }

                return $res;
            }, 500);

            SafeHavenSettlementService::invalidateAccountSnapshotFromVirtualAccount($userVa);

            UsdtLogger::log('[USDT-SALE-PAYOUT] SafeHaven virtual account payout successful', [
                'user_id'   => $user->id,
                'reference' => $event->reference,
                'response'  => $response
            ]);

        } catch (Throwable $e) {
            UsdtLogger::error('[USDT-SALE-PAYOUT] SafeHaven transfer process failed after retries', [
                'user_id'   => $user->id,
                'reference' => $event->reference,
                'error'     => $e->getMessage()
            ]);
        }
    }
}
