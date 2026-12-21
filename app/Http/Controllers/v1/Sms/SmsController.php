<?php

namespace App\Http\Controllers\v1\Sms;

use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Http\Requests\BulkContactUploadRequest;
use App\Http\Requests\GlobalRequest;
use App\Http\Requests\saveContact;
use App\Http\Resources\ContactResource;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\PaymentServiceCharges;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class SmsController extends Controller
{
    public function uploadBulkContact(BulkContactUploadRequest $request): \Illuminate\Http\JsonResponse
    {
        $validated = $request->validated();

        try {
            $file = $request->file('csv_file');

            if (!$file || !$file->isValid()) {
                return response()->json(['success' => false, 'message' => 'Uploaded file is not valid.'], 400);
            }

            if ($file->getClientOriginalExtension() !== 'csv') {
                return response()->json(['success' => false, 'message' => 'Please upload a CSV file.'], 400);
            }

            $path = $file->getPathname();
            if (empty($path) || !file_exists($path)) {
                return response()->json(['success' => false, 'message' => 'Unable to access the uploaded file.'], 400);
            }

            if (!($handle = fopen($path, 'r'))) {
                return response()->json(['success' => false, 'message' => 'Unable to read the uploaded file.'], 400);
            }

            $header = fgetcsv($handle);
            if (!$header) {
                fclose($handle);
                return response()->json(['success' => false, 'message' => 'CSV file is empty or has an invalid format.'], 400);
            }

            $header = array_map('trim', $header);
            $allowedHeaders = ['name', 'phone'];
            $unexpectedHeaders = array_diff($header, $allowedHeaders);

            if (!empty($unexpectedHeaders)) {
                fclose($handle);
                return response()->json([
                    'success' => false,
                    'message' => 'CSV contains unexpected columns: ' . implode(', ', $unexpectedHeaders)
                ], 400);
            }

            $rowCount = 0;
            $insertedCount = 0;
            $errors = [];

            while (($row = fgetcsv($handle)) !== false) {
                $rowCount++;

                if (empty(array_filter($row))) {
                    continue;
                }

                $data = array_combine($header, $row);

                foreach ($allowedHeaders as $field) {
                    if (!array_key_exists($field, $data)) {
                        $data[$field] = null;
                    }
                }

                $rules = [];

                if (isset($data['name'])) {
                    $rules['name'] = 'required|string|max:255';
                }
                if (isset($data['phone'])) {
                    $rules['phone'] = 'nullable|string|max:20';
                }

                $rowValidation = Validator::make($data, $rules);

                if ($rowValidation->fails()) {
                    $errors[] = "Row $rowCount: " . implode(', ', $rowValidation->errors()->all());
                    Log::warning("Skipping row $rowCount due to validation error: ", $rowValidation->errors()->toArray());
                    continue;
                }

                try {
                    Contact::create([
                        'user_id' => Auth::id(),
                        'name'  => trim($data['name'] ?? ''),
                        'phone' => !empty($data['phone']) ? trim($data['phone']) : null,
                    ]);

                    $insertedCount++;
                } catch (\Exception $e) {
                    $errors[] = "Row $rowCount: Failed to create contact - " . $e->getMessage();
                    Log::error("Failed to create contact for row $rowCount: " . $e->getMessage());
                }
            }

            fclose($handle);

            $message = "$insertedCount of $rowCount contacts imported successfully.";
            $response = [
                'success' => true,
                'message' => $message,
                'inserted' => $insertedCount,
                'processed' => $rowCount,
            ];

            if (!empty($errors)) {
                $response['errors'] = $errors;
                Log::warning('CSV Upload Errors:', $errors);
            }

            return response()->json($response);

        } catch (\Throwable $e) {
            Log::error('CSV Upload Failed: ' . $e->getMessage() . ' | Line: ' . $e->getLine() . ' | File: ' . $e->getFile());

            return response()->json([
                'success' => false,
                'message' => 'An error occurred during CSV upload.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    public function saveContact(SaveContact $request)
    {
        #  Validate input directly
        $validated =  $request->validated();

        try {
            $contact = Contact::create([
                'name'  => trim($validated['name']),
                'user_id' => Auth::id(),
                'phone' => !empty($validated['phone']) ? trim($validated['phone']) : null,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Contact saved successfully.',
                'data'    =>  new ContactResource($contact),
            ], 201);

        } catch (\Throwable $e) {
            Log::error('Failed to save contact: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to save contact.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }


    public function getCost(GlobalRequest $request)
    {
        $validated = $request->validated();

        # Retrieve unit cost from settings (default 0 if not set)
        $unitCost = (float) PaymentServiceCharges::get('sms', 0);

        try {
            $numbers = $validated['numbers'];

            # Validate numbers array
            if (!is_array($numbers) || empty($numbers)) {
                return response()->json([
                    'success' => false,
                    'message' => 'The numbers field must be a non-empty array.',
                ], 422);
            }

            # Calculate cost
            $totalCost = count($numbers) * $unitCost;

            return response()->json([
                'success' => true,
                'message' => 'Cost retrieved',
                'data' => [
                    'count' => count($numbers),
                    'cost' => $totalCost,
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error calculating SMS cost.',
                'error' => $e->getMessage()
            ], 500);
        }
    }





    public function sendSMS(GlobalRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $user = Auth::user();

        # Step 1: Verify PIN (never log transaction_pin)
        if (!$this->verifyTransactionPin($user, $validated['transaction_pin'])) {
            return Utility::outputData(false, 'Invalid transaction PIN', null, 403);
        }

        $numbers = $validated['numbers'];
        $message = $validated['message'];

        # Step 2: Calculate cost server-side (never trust client-supplied cost)
        $unitCost = (float) PaymentServiceCharges::get('sms', 0);
        $totalCost = round(count($numbers) * $unitCost, 2);

        # Step 3: Atomic balance check and pre-debit with row lock
        try {
            $wallet = DB::transaction(function () use ($user, $totalCost) {
                $lockedWallet = Wallet::where('user_id', $user->id)->lockForUpdate()->first();
                if (!$lockedWallet) {
                    throw new \RuntimeException('WALLET_NOT_FOUND');
                }
                if ($lockedWallet->amount < $totalCost) {
                    throw new \RuntimeException('INSUFFICIENT_BALANCE');
                }
                $lockedWallet->decrement('amount', $totalCost);
                return $lockedWallet->fresh();
            });
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'WALLET_NOT_FOUND') {
                return Utility::outputData(false, 'Wallet not found', null, 404);
            }
            if ($e->getMessage() === 'INSUFFICIENT_BALANCE') {
                return Utility::outputData(false, 'Insufficient balance', null, 400);
            }
            throw $e;
        }

        try {
            $sentCount = 0;
            $lastPayload = [];
            foreach ($numbers as $number) {

                $lastPayload = [
                    "api_key"   => env('TERMII_API_KEY'),
                    "to"        => $this->formatNumbers($number),
                    "from"      => env('TERMII_SENDER_ID'),
                    "sms"       => $message,
                    "type"      => "plain",
                    "channel"   => "generic"
                ];

                $response = Http::post('https://api.ng.termii.com/api/sms/send', $lastPayload);
                if (!$response->successful() || !isset($response->json()['message_id'])) {
                    # Refund only unsent SMS cost
                    $unsentCost = round((count($numbers) - $sentCount) * $unitCost, 2);
                    if ($unsentCost > 0) {
                        $this->refundWallet($wallet, $unsentCost);
                    }

                    return Utility::outputData(false, "Failed to send SMS to {$number}", $response->json(), 400);
                }
                $sentCount++;
            }

            # All messages sent successfully
            $this->logSmsTransaction($user, $wallet, $totalCost, $lastPayload, [
                "sent_to" => $numbers,
                "count"   => count($numbers),
            ]);

            return Utility::outputData(true, 'SMS sent successfully', [
                "sent_to" => $numbers,
                "count"   => count($numbers),
            ], 200);

        } catch (\Exception $e) {

            # Refund unsent SMS cost if any error occurs
            $unsentCost = round((count($numbers) - ($sentCount ?? 0)) * $unitCost, 2);
            if ($unsentCost > 0) {
                $this->refundWallet($wallet, $unsentCost);
            }

            Log::error("SMS sending error: " . $e->getMessage());

            return Utility::outputData(false, 'Error connecting to Termii API.', $e->getMessage(), 500);
        }
    }







    /**
     * Format numbers to Termii standard (234...)
     * Returns an ARRAY of strings, ready for JSON encoding.
     */
    private function formatNumbers(array|string $numbers): array
    {
        // 1. Convert comma-separated string to array if needed
        if (is_string($numbers)) {
            $numbers = explode(',', $numbers);
        }

        $formatted = array_map(function ($number) {
            $clean = preg_replace('/\D/', '', $number);
            if (str_starts_with($clean, '234')) {
                return $clean;
            }
            if (str_starts_with($clean, '0')) {
                return '234' . substr($clean, 1);
            }
            return '234' . $clean;

        }, $numbers);
        return array_values(array_unique(array_filter($formatted)));
    }


    public function sendSMS001(GlobalRequest $request)
    {
        $validated = $request->validated();
        $user = Auth::user();

        #  Step 1: Verify transaction PIN
        if (!$this->verifyTransactionPin($user, $validated['transaction_pin'])) {
            return Utility::outputData(false, 'Invalid transaction PIN', null, 403);
        }

        #  Step 2: Get balance and wallet
        $balance = Wallet::getBalance();
        if ($balance < $validated['cost']) {
            return Utility::outputData(false, 'Insufficient balance', null, 200);
        }

        $wallet = Wallet::where('user_id', $user->id)->first();
        if (!$wallet) {
            return Utility::outputData(false, 'Wallet not found', null, 404);
        }

        $oldBalance = $wallet->amount;
        $wallet->amount -= $validated['cost'];
        $wallet->save();
        $newBalance = $wallet->amount;

        $payload = [
            'sender_id' => $validated['sender_id'],
            'campaign_name' => $validated['campaign_name'],
            'numbers' => $validated['numbers'],
            'message' => $validated['message']
        ];

        try {
            $response = Http::withToken(env('SENDTRULY_API_KEY'))
                ->post('https://api.sendtruly.com/api/sms/send', $payload);

            if ($response->successful()) {
                $this->logSmsTransaction($user, $wallet, $validated['cost'], $payload, $response->json());
                return Utility::outputData(true, 'SMS sent successfully', $response->json(), 200);
            }

            $this->refundWallet($wallet, $validated['cost']);
            return Utility::outputData(false, 'Failed to send SMS.', $response->json(), $response->status());

        } catch (\Exception $e) {
            $this->refundWallet($wallet, $validated['cost']);
            return Utility::outputData(false, 'Error connecting to SMS API.', $e->getMessage(), 500);
        }
    }


    /**
     * Refund user's wallet
     */
    private function refundWallet(Wallet $wallet, float $amount): void
    {
        $wallet->amount += $amount;
        $wallet->save();
    }
    /**
     * Log a wallet transaction
     */
    private function logSmsTransaction(User $user, Wallet $wallet, float $amount, array $payload, array $response): void
    {
        TransactionLog::create([
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'type' => 'debit',
            'category' => 'sms',
            'amount' => $amount,
            'transaction_reference' => Utility::txRef("sms", "system"),
            'service_type' => 'sms',
            'amount_before' => $wallet->amount + $amount,
            'amount_after' => $wallet->amount,
            'status' => 'successful',
            'provider' => 'Termii',
            'channel' => 'internal',
            'image' => "",
            'currency' => 'NGN',
            'description' => "Sent SMS campaign",
            'provider_response' => json_encode($response),
            'payload' => json_encode($payload),
        ]);
    }



    /**
     * Verify user's transaction PIN
     */
    private function verifyTransactionPin($user, string $pin): bool
    {
        #  Implement your PIN verification logic here
        #  This could be hashed PIN comparison
        return password_verify($pin, $user->pin);
    }


}
