<?php

namespace App\Services\AI;

use App\Http\Controllers\v1\AI\AiAssistantController;
use App\Http\Controllers\v1\Bill\BillController;
use App\Http\Controllers\v1\Payment\PaystackTransferController;
use App\Http\Controllers\v1\VirtualCard\CardController;
use App\Http\Requests\GlobalRequest;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Arr;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Services\VendingService;

class IntentRegistry
{
    /**
     * Return intent mapping config
     */
    public function getMapping(string $intent = null): ?array
    {
        $map = [
            'buy_airtime' => [
                'description' => 'Buy airtime for a user. Requires the amount, phone number, network provider and transaction pin.',
                'required' => ['product_code', 'amount', 'phone_number', 'transaction_pin'],
                'handler' => [BillController::class, 'buyAirtime'],
                'request' => GlobalRequest::class,
                'payload' => function(array $p) {
                    return [
                        'product_code' => $p['product_code'] ?? null,
                        'amount' => $p['amount'] ?? null,
                        'phone_number' => $p['phone_number'] ?? null,
                        'transaction_pin' => $p['transaction_pin'] ?? null,
                    ];
                },
            ],
            'buy_data' => [
                'description' => 'Buy data for a user. Requires the amount, phone number, network provider, variation code, and transaction pin.',
                'required' => ['product_code', 'amount', 'phone_number', 'variation_code', 'transaction_pin'],
                'handler' => [BillController::class, 'buyData'],
                'request' => GlobalRequest::class,
                'payload' => function(array $p) {
                    return [
                        'product_code' => $p['product_code'] ?? null,
                        'amount' => $p['amount'] ?? null,
                        'phone_number' => $p['phone_number'] ?? null,
                        'variation_code' => $p['variation_code'] ?? null,
                        'transaction_pin' => $p['transaction_pin'] ?? null,
                    ];
                },
            ],
            'buy_electricity' => [
                'description' => 'Buy electricity for a user. Requires the meter number, disco, amount, electricity type, variation code, and transaction pin.',
                'required' => ['meter_number', 'disco', 'amount', 'electricity_type', 'variation_code', 'transaction_pin'],
                'handler' => [BillController::class, 'buy_electricity'],
                'request' => GlobalRequest::class,
                'payload' => function(array $p) {
                    return [
                        'electricity_type' => $p['electricity_type'] ?? null,
                        'meter_number' => $p['meter_number'] ?? null,
                        'disco' => $p['disco'] ?? null,
                        'variation_code' => $p['variation_code'] ?? null,
                        'amount' => $p['amount'] ?? null,
                        'phone_number' => $p['phone_number'] ?? null,
                        'transaction_pin' => $p['transaction_pin'] ?? null,
                    ];
                },
            ],
            'create_virtual_card' => [
                'description' => 'Create a virtual card for a user. Requires the card type and card brand.',
                'required' => ['card_type', 'card_brand'],
                'handler' => [CardController::class, 'createNairaCard'],
                'request' => GlobalRequest::class,
                'payload' => function(array $p) {
                    $type = $p['card_type'] ?? 'virtual';
                    $brand = $p['card_brand'] ?? null;

                    if ($brand && !in_array(strtolower($brand), ['verve', 'afrigo'])) {
                        $brand = 'verve';
                    }

                    return [
                        'type' => $type,
                        'brand' => $brand,
                        'amount' => $p['amount'] ?? null,
                        'transaction_pin' => $p['transaction_pin'] ?? null,
                    ];
                },
            ],
            'bank_transfer' => [
                'description' => 'Transfer money to a bank account. This is an interactive process where I will ask for details like the bank name, account number, amount, and transaction pin. I will also confirm the account name with you.',
                'required' => ['amount', 'account_number', 'transaction_pin'],
                'handler' => [PaystackTransferController::class, 'transferToBank'],
                'request' => GlobalRequest::class,
                'payload' => function(array $p) {
                    return [
                        'amount' => $p['amount'] ?? null,
                        'account_number' => $p['account_number'] ?? null,
                        'bank_code' => $p['bank_code'] ?? null,
                        'account_name' => $p['account_name'] ?? null,
                        'narration' => $p['narration'] ?? 'Transfer via AI assistant',
                        'transaction_pin' => $p['transaction_pin'] ?? null,
                    ];
                },
            ],
            'wallet_fund' => [
                'description' => 'Fund a user\'s wallet. Requires the amount, source, and transaction pin.',
                'required' => ['amount', 'source', 'transaction_pin'],
                'handler' => [PaystackTransferController::class, 'fundWallet'],
                'request' => GlobalRequest::class,
                'payload' => function(array $p) {
                    return [
                        'amount' => $p['amount'] ?? null,
                        'source' => $p['source'] ?? 'bank_transfer',
                        'transaction_pin' => $p['transaction_pin'] ?? null,
                    ];
                },
            ],
            'get_virtual_card' => [
                'description' => 'Get a user\'s virtual card details.',
                'required' => [],
                'handler' => [CardController::class, 'getCard'],
                'request' => GlobalRequest::class,
                'payload' => function (array $p) {
                    return [];
                }
            ],
            'get_wallet_balance' => [
                'description' => 'Get a user\'s wallet balance.',
                'required' => [],
                'handler' => [AiAssistantController::class, 'getWalletBalance'],
                'request' => GlobalRequest::class,
                'payload' => function (array $p) {
                    return [];
                }
            ],
        ];

        if ($intent) {
            return $map[$intent] ?? null;
        }
        return $map;
    }

    /**
     * Enrich/normalize params
     * CRITICAL: Must preserve all input params
     */
    public function enrich(string $intent, array $params, $user): array
    {
        $enrichedParams = $params;
        $missing = [];
        $message = null;

        switch ($intent) {
            case 'buy_airtime':
                $enrichedParams = $this->enrichAirtime($enrichedParams, $missing, $message);
                break;

            case 'buy_data':
                [$enrichedParams, $missing, $message] = $this->enrichBuyData($enrichedParams, $missing, $message);
                break;

            case 'buy_electricity':
                $enrichedParams = $this->enrichElectricity($enrichedParams, $missing, $message);
                break;

            case 'bank_transfer':
                [$enrichedParams, $missing, $message] = $this->enrichBankTransfer($enrichedParams, $user);
                break;

            case 'create_virtual_card':
                $enrichedParams = $this->enrichVirtualCard($enrichedParams, $missing, $message);
                break;
        }

        $enrichedParams = $this->normalizeAmount($enrichedParams);
        $enrichedParams = $this->normalizePhoneNumber($enrichedParams);

        Log::info('Enrichment Complete', [
            'intent' => $intent,
            'input_params' => $params,
            'enriched_params' => $enrichedParams,
            'missing' => $missing
        ]);

        return [$enrichedParams, array_values(array_unique($missing)), $message];
    }

    /**
     * Enrich airtime purchase params
     */
    private function enrichAirtime(array $params, array &$missing, ?string &$message): array
    {
        if (empty($params['product_code']) && !empty($params['network'])) {
            $params['product_code'] = strtolower($params['network']);
        }

        if (!empty($params['product_code'])) {
            $params['product_code'] = strtolower($params['product_code']);
        }

        $validNetworks = ['mtn', 'airtel', 'glo', '9mobile'];

        if (empty($params['product_code'])) {
        } elseif (!in_array($params['product_code'], $validNetworks)) {
            $missing[] = 'product_code';
            $message = "Invalid network detected. Please specify MTN, Airtel, Glo, or 9mobile.";
            unset($params['product_code']);
        }

        return $params;
    }

    /**
     * Enrich electricity purchase params
     */
    private function enrichElectricity(array $params, array &$missing, ?string &$message): array
    {
        if (!empty($params['disco'])) {
            $params['disco'] = strtolower($params['disco']);
        }

        if (empty($params['electricity_type']) && !empty($params['variation_code'])) {
            if (stripos($params['variation_code'], 'prepaid') !== false) {
                $params['electricity_type'] = 'prepaid';
            } elseif (stripos($params['variation_code'], 'postpaid') !== false) {
                $params['electricity_type'] = 'postpaid';
            }
        }

        return $params;
    }

    /**
     * Enrich bank transfer params
     */
    private function enrichBankTransfer(array $params, $user): array
    {
        $missing = [];
        $message = null;

        if (empty($params['bank_code']) && !empty($params['bank_name'])) {
            try {
                $ctrl = App::make(PaystackTransferController::class);
                $banks = $ctrl->getBanks();
                $banksData = is_array($banks) ? $banks : (method_exists($banks, 'getData') ? $banks->getData(true) : []);

                $found = null;
                foreach (data_get($banksData, 'data', []) as $b) {
                    if (isset($b['name']) && isset($b['code'])) {
                        if (stripos($b['name'], $params['bank_name']) !== false ||
                            stripos($params['bank_name'], $b['name']) !== false) {
                            $found = $b;
                            break;
                        }
                    }
                }

                if ($found) {
                    $params['bank_code'] = $found['code'];
                    $params['bank_name'] = $found['name'];
                } else {
                    $missing[] = 'bank_code';
                    $message = 'Could not find bank code for "'.$params['bank_name'].'". Please provide the bank code.';
                }
            } catch (\Throwable $e) {
                Log::warning('Bank lookup failed', ['error' => $e->getMessage()]);
                $missing[] = 'bank_code';
                $message = 'Please provide the bank code.';
            }
        }

        if (empty($params['narration'])) {
            $params['narration'] = 'Transfer via AI assistant';
        }

        // Attempt to resolve account name if bank_code and account_number are available and account_name is not yet set
        if (!empty($params['bank_code']) && !empty($params['account_number']) && empty($params['account_name'])) {
            try {
                $ctrl = App::make(PaystackTransferController::class);
                $request = new Request([
                    'account_number' => $params['account_number'],
                    'bank_code' => $params['bank_code']
                ]);
                // Temporarily replace the global request to pass validated data
                $originalRequest = App::make('request');
                App::instance('request', $request);

                $response = $ctrl->resolveAccount($request);
                $responseData = $response->getData(true);

                // Restore original request
                App::instance('request', $originalRequest);

                if (isset($responseData['status']) && $responseData['status'] === true && !empty($responseData['data']['account_name'])) {
                    $params['account_name'] = $responseData['data']['account_name'];
                    // Add a special "missing" field to trigger confirmation
                    $missing[] = 'account_name_confirmation';
                    $message = "Please confirm you want to transfer to {$params['account_name']} ({$params['account_number']} - {$params['bank_name']}). Yes or No?";
                } else {
                    $missing[] = 'account_number'; // If resolution fails, re-ask for account number
                    $message = "Could not resolve account name for the provided details. Please double-check the account number and bank. " . ($responseData['message'] ?? '');
                }
            } catch (\Throwable $e) {
                Log::warning('Account resolution failed', ['error' => $e->getMessage()]);
                $missing[] = 'account_number';
                $message = 'An error occurred while resolving the account. Please try again.';
            }
        }

        return [$params, $missing, $message];
    }

    /**
     * Enrich virtual card params
     */
    private function enrichVirtualCard(array $params, array &$missing, ?string &$message): array
    {
        if (empty($params['card_type'])) {
            $params['card_type'] = 'virtual';
        }

        if (!empty($params['card_brand'])) {
            $params['card_brand'] = strtolower($params['card_brand']);
        }

        return $params;
    }

    /**
     * Enrich data purchase params
     * @param array $params
     * @param array $missing
     * @param string|null $message
     * @return array
     */
    private function enrichBuyData(array $params, array &$missing, ?string &$message): array
    {
        $dataAirtimeList = [
            ['name' => 'Mtn', 'data_code' => "mtn-data"],
            ['name' => '9mobile', 'data_code' => "etisalat-data"],
            ['name' => 'Airtel', 'data_code' => "airtel-data"],
            ['name' => 'Glo', 'data_code' => "glo-data"],
        ];

        // Ensure product_code is normalized if network is provided
        if (empty($params['product_code']) && !empty($params['network'])) {
            $params['product_code'] = strtolower($params['network']);
        }

        if (!empty($params['product_code'])) {
            $params['product_code'] = strtolower($params['product_code']);
        }

        // --- Step 1: Identify data_code based on product_code (network) ---
        $dataCode = null;
        if (!empty($params['product_code'])) {
            foreach ($dataAirtimeList as $networkOption) {
                if ($networkOption['data_code'] === $params['product_code'] ||
                    strtolower($networkOption['name']) === $params['product_code']) {
                    $dataCode = $networkOption['data_code'];
                    break;
                }
            }
        }

        // --- Step 2: Handle interactive flow for variation_code ---
        if (empty($params['variation_code'])) {
            // Check if we previously fetched variations and are awaiting selection
            $pendingDataVariations = session('pending_data_variations');

            if ($pendingDataVariations && !empty($params['selection'])) {
                // User provided a selection, try to match it
                $selection = (int)$params['selection'];
                if (isset($pendingDataVariations[$selection - 1])) {
                    $selectedVariation = $pendingDataVariations[$selection - 1];
                    $params['variation_code'] = $selectedVariation['variation_code'];
                    $params['amount'] = $selectedVariation['variation_amount']; // Auto-set amount
                    session()->forget('pending_data_variations'); // Clear session
                } else {
                    $missing[] = 'variation_code';
                    $message = "Invalid selection. Please choose a number from the list provided.";
                    return [$params, $missing, $message];
                }
            } elseif ($dataCode && !$pendingDataVariations) {
                // We have a dataCode but no variations yet, fetch them
                $vendingService = new VendingService();

                // Temporarily mock the request() helper for getDataSubOption
                $originalRequest = request();
                $mockRequest = new Request(['data_code' => $dataCode]);
                App::instance('request', $mockRequest);

                $response = $vendingService->getDataSubOption();

                // Restore original request
                App::instance('request', $originalRequest);

                $responseData = $response->getData(true);

                if (isset($responseData['status']) && $responseData['status'] === true && !empty($responseData['data'])) {
                    $variations = $responseData['data'];
                    session(['pending_data_variations' => $variations]);

                    $message = "I found the following data plans for {$params['product_code']}:\n";
                    foreach ($variations as $index => $variation) {
                        $message .= ($index + 1) . ". {$variation['name']} (₦{$variation['variation_amount']})\n";
                    }
                    $message .= "Please reply with the number of your preferred plan.";
                    $missing[] = 'variation_code'; // Mark as missing to force user selection
                    return [$params, $missing, $message]; // Early exit to await user selection

                } else {
                    $message = "Could not retrieve data plans for {$params['product_code']}. " . ($responseData['message'] ?? 'Please try again later.');
                    $missing[] = 'product_code'; // Keep product_code missing if variations couldn't be fetched
                    return [$params, $missing, $message];
                }
            }
            // If dataCode is missing or we are in an unknown state, mark product_code as missing
            if (empty($dataCode) && empty($params['variation_code'])) {
                $missing[] = 'product_code';
            }
        }


        // If variation_code is still missing after all attempts
        if (empty($params['variation_code'])) {
            $missing[] = 'variation_code';
        }

        // If product_code is still missing, add it
        if (empty($params['product_code'])) {
            $missing[] = 'product_code';
        }

        return [$params, $missing, $message];
    }


    /**
     * Normalize amount values
     */
    private function normalizeAmount(array $params): array
    {
        if (isset($params['amount'])) {
            if (is_string($params['amount'])) {
                // Remove commas, spaces, currency symbols
                $clean = preg_replace('/[^\d]/', '', $params['amount']);
                if ($clean !== '') {
                    $params['amount'] = (int)$clean;
                }
            } else {
                $params['amount'] = (int)$params['amount'];
            }
        }

        return $params;
    }

    /**
     * Normalize phone number
     */
    private function normalizePhoneNumber(array $params): array
    {
        if (isset($params['phone_number'])) {
            $phone = preg_replace('/[^\d]/', '', $params['phone_number']);

            if (substr($phone, 0, 3) === '234') {
                $phone = '0' . substr($phone, 3);
            }

            $params['phone_number'] = $phone;
        }

        return $params;
    }

    /**
     * Generate confirmation message showing what we already have
     * This creates a friendly confirmation of understood parameters before asking for missing ones
     */
    public function generateConfirmation(string $intent, array $params, array $missing): string
    {
        $confirmations = [];
        $actionLabel = $this->getIntentLabel($intent);

        switch ($intent) {
            case 'buy_airtime':
                // Confirm network
                if (!empty($params['product_code'])) {
                    $network = strtoupper($params['product_code']);
                    $confirmations[] = "{$network} airtime";
                }

                // Confirm amount
                if (!empty($params['amount'])) {
                    $confirmations[] = "₦" . number_format($params['amount']);
                }

                // Confirm phone number
                if (!empty($params['phone_number'])) {
                    $phone = $this->formatPhoneNumber($params['phone_number']);
                    $confirmations[] = "to {$phone}";
                }

                // Build message
                if (!empty($confirmations)) {
                    return "Got it! " . implode(' ', $confirmations) . ".";
                }
                break;

            case 'buy_electricity':
                $parts = [];

                // DISCO
                if (!empty($params['disco'])) {
                    $parts[] = strtoupper($params['disco']);
                }

                // Electricity type
                if (!empty($params['electricity_type'])) {
                    $parts[] = ucfirst($params['electricity_type']);
                }

                // Amount
                if (!empty($params['amount'])) {
                    $parts[] = "₦" . number_format($params['amount']);
                }

                // Meter number
                if (!empty($params['meter_number'])) {
                    $parts[] = "meter " . $params['meter_number'];
                }

                if (!empty($parts)) {
                    return "Got it! " . implode(' ', $parts) . " electricity.";
                }
                break;

            case 'bank_transfer':
                $parts = [];

                // Amount first (most important)
                if (!empty($params['amount'])) {
                    $parts[] = "₦" . number_format($params['amount']);
                }

                // Account details
                if (!empty($params['account_number'])) {
                    $accountInfo = $params['account_number'];

                    // Add bank name if available
                    if (!empty($params['bank_name'])) {
                        $accountInfo .= " ({$params['bank_name']})";
                    }

                    if (!empty($params['account_name'])) {
                        $parts[] = "to {$params['account_name']} ({$accountInfo})";
                    } else {
                        $parts[] = "to account {$accountInfo}";
                    }
                }

                if (!empty($parts)) {
                    return "Got it! Transferring " . implode(' ', $parts) . ".";
                }
                break;

            case 'create_virtual_card':
                $parts = [];

                // Card type
                if (!empty($params['card_type'])) {
                    $parts[] = ucfirst($params['card_type']);
                }

                if (!empty($params['card_brand'])) {
                    $brand = ucfirst($params['card_brand']);
                    $parts[] = $brand;
                }

                if (!empty($params['amount'])) {
                    $parts[] = "with ₦" . number_format($params['amount']);
                }

                if (!empty($parts)) {
                    return "Got it! Creating " . implode(' ', $parts) . " card.";
                }
                break;

            case 'wallet_fund':
                $parts = [];

                if (!empty($params['amount'])) {
                    $parts[] = "₦" . number_format($params['amount']);
                }

                if (!empty($params['source'])) {
                    $source = str_replace('_', ' ', $params['source']);
                    $parts[] = "via " . ucwords($source);
                }

                if (!empty($parts)) {
                    return "Got it! Funding wallet with " . implode(' ', $parts) . ".";
                }
                break;
        }

        if (empty($confirmations) && empty($parts)) {
            return "I understand you want to {$actionLabel}.";
        }

        return '';
    }

    /**
     * Format phone number for display
     */
    private function formatPhoneNumber(string $phone): string
    {
        $clean = preg_replace('/[^\d]/', '', $phone);

        if (strlen($clean) === 11 && substr($clean, 0, 1) === '0') {
            return substr($clean, 0, 4) . ' ' . substr($clean, 4, 3) . ' ' . substr($clean, 7);
        }

        return $clean;
    }

    /**
     * Generate a follow-up question for missing fields
     */
    public function generateFollowUp(string $intent, array $missing, array $params): string
    {
        $labels = [
            'product_code' => 'network (MTN, Airtel, Glo, 9mobile)',
            'phone_number' => 'phone number',
            'transaction_pin' => '4-digit transaction PIN',
            'amount' => 'amount',
            'electricity_type' => 'meter type (prepaid/postpaid)',
            'meter_number' => 'meter number',
            'variation_code' => 'variation code',
            'disco' => 'DISCO provider',
            'card_type' => 'card type (virtual/physical)',
            'card_brand' => 'card brand (Verve/AfriGo)',
            'account_number' => 'account number',
            'bank_code' => 'bank code',
            'bank_name' => 'bank name',
            'account_name' => 'account name',
            'account_name_confirmation' => 'confirmation for the account name',
            'narration' => 'narration',
            'source' => 'funding source',
        ];

        // Special handling for account name confirmation
        if ($intent === 'bank_transfer' && in_array('account_name_confirmation', $missing) && isset($params['account_name'])) {
            return "Please confirm if this is the correct recipient: {$params['account_name']} ({$params['account_number']}) at {$params['bank_name']} - Yes or No?";
        }

        $parts = [];
        foreach ($missing as $m) {
            // Skip account_name_confirmation if it's not the primary missing field
            if ($m === 'account_name_confirmation' && $intent === 'bank_transfer') {
                continue;
            }
            $parts[] = $labels[$m] ?? $m;
        }

        if (empty($parts)) {
            return ''; // No actual missing fields to ask for
        }

        if (count($parts) === 1) {
            return "Please provide your " . $parts[0] . ".";
        }

        $last = array_pop($parts);
        return "Please provide: " . implode(', ', $parts) . " and " . $last . ".";
    }

    /**
     * Get human-readable intent label
     */
    private function getIntentLabel(string $intent): string
    {
        return match($intent) {
            'buy_airtime' => 'buy airtime',
            'buy_electricity' => 'pay for electricity',
            'bank_transfer' => 'transfer money',
            'create_virtual_card' => 'create a virtual card',
            'wallet_fund' => 'fund your wallet',
            default => $intent,
        };
    }
}
