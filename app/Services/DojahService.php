<?php

namespace App\Services;

use App\Helpers\PaymentLogger;
use Illuminate\Support\Facades\Http;

class DojahService
{
    /**
     * Lookup NIN Advance details from Dojah API
     *
     * @param string $nin
     * @return array|null
     * @throws \Exception
     */



    public function     lookupNinAdvance(string $nin): ?array
    {
        $payload = ['nin' => $nin];

        $response = $this->callDojahApi('/api/v1/kyc/nin/advance', $payload, 'GET');

        $data = $response->json();

        PaymentLogger::log('Dojah NIN Advance response', $data);

        if (!$response->successful() || !isset($data['entity'])) {

            PaymentLogger::error('NIN verification service unavailable', [
                'response' => $data
            ]);

            return [
                'error' => $data['error']
                    ?? 'Verification service not available, try again later.'
            ];
        }

        return $data['entity'];
    }




    public function lookupBVNAdvance(string $bvn): ?array
    {
        $payload = ['bvn' => $bvn];

        $response = $this->callDojahApi('/api/v1/kyc/bvn/advance', $payload, 'GET');

        $data = $response->json();

        PaymentLogger::log('Dojah BVN Advance response', $data);

        if (!$response->successful() || !isset($data['entity'])) {

            PaymentLogger::error('BVN verification service unavailable', [
                'response' => $data
            ]);

            return [
                'error' => $data['error']
                    ?? 'Verification service not available, try again later.'
            ];
        }

        return $data['entity'];
    }

    private function callDojahApi(string $endpoint, array $payload = [], string $method = 'POST')
    {
        $http = Http::withHeaders([
            'AppId' => config('services.dojah.app_id'),
            'Authorization' => config('services.dojah.secret_key'),
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ])->timeout(30);

        $url = config('services.dojah.base_url') . $endpoint;

        return match (strtoupper($method)) {
            'GET' => $http->get($url, $payload),
            'POST' => $http->post($url, $payload),
            'PUT' => $http->put($url, $payload),
            'PATCH' => $http->patch($url, $payload),
            'DELETE' => $http->delete($url, $payload),
            default => throw new \InvalidArgumentException("Unsupported HTTP method: {$method}")
        };
    }

}
