<?php

namespace App\Http\Resources;

use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\UsdtTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserTransactionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     */
    public function toArray(Request $request): array
    {
        // Check which model type this is
        if ($this->resource instanceof TransactionLog) {
            return $this->formatTransactionLog();
        }

        if ($this->resource instanceof UsdtTransaction) {
            return $this->formatUsdtTransaction();
        }

        return [];
    }

    protected function formatTransactionLog(): array
    {
        $payload = $this->decodeJson($this->payload);
        $providerResponse = $this->decodeJson($this->provider_response);
        $serviceType = strtolower($this->service_type ?? '');

        $isVirtualFunding = in_array(strtolower($this->category ?? ''), [
            'virtual_card_withdrawal'
        ]);

        $total = $this->amount + $this->charges;

        return [
            'type' => 'Transaction',
            'source' => 'transaction_log',
            'id' => $this->id,
            'attributes' => [
                'user_id' => $this->user_id,
                'reference' => $this->transaction_reference,
                'service_type' => $this->service_type,
                'amount' => $this->amount,
                'charges' => $this->charges,
                'amount_after' => $this->amount_after,
                'amount_before' => $this->amount_before,
                'total' => $total,
                'payload' => match ($serviceType) {
                    'electricity' => $this->formatElectricityPayload($payload),
                    'airtime' => $this->formatAirtimePaylode($payload),
                    'data' => $this->formatDataPaylode($payload),
                    'betting-payment' => $payload,
                    'external_bank_transfer' => $this->formatExternalBankTransfer($payload),
                    'international_airtime' => $this->formatInternationalAirtimePayload($payload),
                    default => null,
                },
                'provider_response' => match ($serviceType) {
                    'electricity' => $this->formatElectricityProviderResponse($providerResponse),
                    'waec' => $this->formatWaecProviderResponse($providerResponse),
                    'external_bank_transfer' => $this->formatTransferResponse($providerResponse),
                    'external_bank_deposit' => $this->formatDepositResponse($providerResponse),
                    default => null,
                },
                'status' => $this->status,
                'image' => $this->image ?? "",
                'provider' => $this->provider,
                'channel' => $this->channel,
                'currency' => $this->currency,
                'type' => $this->type,
                'description' => $this->description,
                'created_at' => $this->created_at,
            ],
        ];
    }

    protected function formatUsdtTransaction(): array
    {
        return [
            'type' => 'Transaction',
            'source' => 'usdt_transaction',
            'id' => $this->id,
            'attributes' => [
                'user_id' => $this->usdtWallet->user_id ?? null,
                'reference' => $this->reference,
                'service_type' => 'USDT_Wallet',
                'amount' => $this->amount,
                'charges' => $this->fees,
                'amount_after' => $this->amount_after,
                'amount_before' => $this->amount_before,
                'total' => $this->amount + $this->fees,
                'payload' => [
                    'hash' => $this->hash,
                    'chain' => $this->chain,
                    'action' => $this->action,
                    'confirmations' => $this->confirmations,
                ],
                'provider_response' => null,
                'status' => 'completed',
                'image' => "",
                'provider' => 'USDT',
                'channel' => $this->channel,
                'currency' => 'USDT',
                'type' => $this->type,
                'description' => $this->description,
                'created_at' => $this->created_at,
                'updated_at' => $this->updated_at,
            ],
        ];
    }

    private function decodeJson($data)
    {
        if (is_string($data)) {
            $decoded = json_decode($data, true);
            return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
        }
        return $data;
    }

    private function formatElectricityPayload(?array $payload): ?array
    {
        if (!$payload) return null;

        return [
            'electricity_type' => $payload['electricity_type'] ?? null,
            'meter_number' => $payload['meter_number'] ?? null,
            'amount' => $payload['amount'] ??   null,
            'description' => $payload['description'] ?? null,
        ];
    }

    private function formatInternationalAirtimePayload(?array $payload): ?array
    {
        if (!$payload) return null;

        return [
            'phone_number' => $payload['phone_number'] ?? null,
            'description' => $payload['description'] ?? null,
        ];
    }

    private function formatElectricityProviderResponse(?array $response): ?array
    {
        if (!$response) return null;

        $provider = Settings::get("preferred_provider");

        $transaction = $response['content']['transactions'] ?? [];

        // Default values
        $units = null;
        $token = null;

        // =========================
        // 9PSB FORMAT
        // =========================
        if ($provider === "9psb") {

            $data = $response['data'] ?? [];

            $units = !empty($data['otherField'])
                ? str_replace('Units:', '', $data['otherField'])
                : null;

            $token = !empty($data['token'])
                ? str_replace('Token:', '', $data['token'])
                : null;
        }

        // =========================
        // DEFAULT PROVIDERS
        // =========================
        else {

            $token = $response['token']
                ?? ($response['purchased_code'] ?? null);

            $units = $response['units'] ?? null;
        }

        return [
            'product_name'     => $transaction['product_name'] ?? null,
            'unique_element'   => $transaction['unique_element'] ?? null,
            'type'             => $transaction['type'] ?? null,
            'email'            => $transaction['email'] ?? null,
            'purchased_code'   => $response['purchased_code'] ?? null,
            'phone'            => $transaction['phone'] ?? null,
            'CustomerAddress'  => $response['customerAddress'] ?? null,
            'customerName'     => $response['customerName'] ?? null,

            'token'            => $token,
            'units'            => $units,

            'ReceiptNumber'    => $response['ReceiptNumber'] ?? null,
            'transaction_date' => $response['transaction_date'] ?? now(),
        ];
    }


    private function formatWaecProviderResponse(array $providerResponse): array
    {
        $transaction = $providerResponse['content']['transactions'] ?? [];

        return [
            'product' => $transaction['product_name'] ?? 'WAEC Result Checker PIN',
            'unit_price' => $transaction['unit_price'] ?? null,
            'quantity' => $transaction['quantity'] ?? null,
            'total_amount' => $transaction['total_amount'] ?? null,
            'status' => $transaction['status'] ?? null,
            'transaction_date' => $providerResponse['transaction_date'] ?? null,
            'cards' => $providerResponse['cards'] ?? null,
        ];
    }

    private function formatTransferResponse(mixed $providerResponse): array
    {
        $provider = Settings::get("preferred_provider");

        if ($provider === "safehaven") {
            return [
                "accountName" => $providerResponse['accountName'] ?? null,
                "senderName"  => $providerResponse['senderName'] ?? null,
                "sessionId"   => $providerResponse['safehaven_response']['data']['sessionId'] ?? null
            ];
        }

        return [];
    }


    private function formatDepositResponse(mixed $providerResponse): array
    {
        $provider = Settings::get("preferred_provider");

        if ($provider === "safehaven") {
            $innerData = $providerResponse['data']['data'] ?? [];

            return [
                "accountName"   => $innerData['creditAccountName'] ?? null,
                "accountNumber" => $innerData['creditAccountNumber'] ?? null,
                "senderName"    => $innerData['debitAccountName'] ?? null,
                "senderNumber"  => $innerData['debitAccountNumber'] ?? null,
                "sessionId"     => $innerData['sessionId'] ?? null,
                "amount"        => $innerData['amount'] ?? 0,
                "status"        => $innerData['status'] ?? 'unknown'
            ];
        }

        return [];
    }

    private function formatExternalBankTransfer(mixed $payload): array
    {
        return [
            'account_name' => $payload['accountNumber'] ?? null,
            'narration' => $payload['narration'] ?? null,
            'bank_name' => $payload['bank_name'] ?? null,
        ];
    }

    private function formatAirtimePaylode(?array $payload): ?array
    {
        if (!$payload) return null;

        return [
            'network' => isset($payload['product_code']) ? strtoupper($payload['product_code']) : null,
            'description' => $payload['description'] ?? null,
            'beneficiary' => $payload['phone_number'] ?? null,
        ];
    }

    private function formatDataPaylode(?array $payload): ?array
    {
        if (!$payload) return null;

        return [
            'network' => isset($payload['product_code']) ? strtoupper($payload['product_code']) : null,
            'description' => $payload['description'] ?? null,
            'beneficiary' => $payload['phone_number'] ?? null,
        ];
    }
}
