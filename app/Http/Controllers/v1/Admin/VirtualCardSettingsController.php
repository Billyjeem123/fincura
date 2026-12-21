<?php

namespace App\Http\Controllers\v1\Admin;

use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Models\Settings;
use App\Models\User;
use App\Models\VirtualCardDeletionRequest;
use App\Notifications\VirtualCardDeletionProcessedNotification;
use App\Services\StrollWalletService;
use App\Services\ZiiroPayWalletService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class VirtualCardSettingsController extends Controller
{
    /**
     * Display the virtual card settings page
     */
    public function index(ZiiroPayWalletService $ziiroPayWalletService)
    {
        $strollwalletBuyRate = Utility::getConversionRate();
        $strollwalletSellRate = Utility::getStrowalletSellRate();

        // 1. Fetch wallet balance using ZiiroPayWalletService
        $balanceResponse = $ziiroPayWalletService->getUsdBalance();

        $walletBalance = null;
        if ($balanceResponse['success'] ?? false) {
            $walletBalance = $balanceResponse['data']['balance'] ?? '0.00';
        }

        // 2. Retrieve the alert/recovery email stored for low balance notifications
        $alertEmail = Settings::get('admin_alert_email', config('mail.admin_address', 'Not Set'));

        return view('dashboard.card.virtual-card.main', compact(
            'strollwalletBuyRate',
            'strollwalletSellRate',
            'walletBalance',
            'alertEmail'
        ));
    }





    /**
     * Store or update virtual card settings
     */

    public function store(Request $request)
    {
        try {
            $markupSettings = ['buy_rate_markup', 'sell_rate_markup'];
            $feeSettings = [
                'virtual_card_topup_fee',
                'virtual_card_creation_fee',
                'virtual_card_account_fee',
                'withdrawal_fee'
            ];

            $validated = $request->validate([
                'setting_type' => 'required|string|in:' . implode(',', array_merge($markupSettings, $feeSettings)),
                'conversion_rate' => 'nullable|numeric|min:0',
                'fee_type' => 'required_if:setting_type,' . implode(',', $feeSettings) . '|nullable|string|in:fixed,percentage,fixed_plus_percentage,percentage_capped',
                'fixed_fee' => 'nullable|numeric|min:0',
                'percentage_fee' => 'nullable|numeric|min:0|max:100',
                'max_fee' => 'nullable|numeric|min:0'
            ]);

            $type = $validated['setting_type'];

            if (in_array($type, $markupSettings)) {
                $markupValue = $request->input('conversion_rate', 0);
                Settings::set($type, $markupValue);

                $label = ($type === 'buy_rate_markup') ? 'Buy Rate Markup' : 'Sell Rate Markup';
                return back()->with('success', "{$label} updated to ₦{$markupValue}.");
            }

            // Save fee structure with max_fee support
            $feeStructure = [
                'fee_type' => $validated['fee_type'],
                'fixed_fee' => floatval($validated['fixed_fee'] ?? 0),
                'percentage_fee' => floatval($validated['percentage_fee'] ?? 0),
                'max_fee' => isset($validated['max_fee']) && $validated['max_fee'] !== '' ? floatval($validated['max_fee']) : null,
            ];

            if ($feeStructure['fixed_fee'] == 0 && $feeStructure['percentage_fee'] == 0) {
                return back()->withInput()->with('error', 'Please enter at least one fee value.');
            }

            Settings::set($type, json_encode($feeStructure));

            $labels = [
                'virtual_card_topup_fee'   => 'Top Up Fee',
                'virtual_card_creation_fee' => 'Card Creation Fee',
                'virtual_card_account_fee'  => 'Account Fee',
                'withdrawal_fee'            => 'Withdrawal Fee',
            ];

            return back()->with('success', ($labels[$type] ?? 'Setting') . " updated successfully.");

        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors())->withInput()->with('error', 'Please check the form for errors.');
        } catch (\Throwable $e) {
            Log::error("Failed to save setting: {$e->getMessage()}", ['type' => $request->setting_type]);
            return back()->withInput()->with('error', 'Something went wrong. Please try again.');
        }
    }




    public function store001(Request $request)
    {
        try {
            // 1. Define the two categories of settings
            $markupSettings = ['buy_rate_markup', 'sell_rate_markup'];
            $feeSettings = [
                'virtual_card_topup_fee',
                'virtual_card_creation_fee',
                'virtual_card_account_fee',
                'withdrawal_fee'
            ];

            // 2. Validate basic structure first
            $validated = $request->validate([
                'setting_type' => 'required|string|in:' . implode(',', array_merge($markupSettings, $feeSettings)),
                'conversion_rate' => 'nullable|numeric|min:0', // Used for markups
                'fee_type' => 'required_if:setting_type,' . implode(',', $feeSettings) . '|nullable|string|in:fixed,percentage,fixed_plus_percentage',
                'fixed_fee' => 'nullable|numeric|min:0',
                'percentage_fee' => 'nullable|numeric|min:0|max:100',
            ]);

            $type = $validated['setting_type'];

            // 3. Handle Floating Spread Markups (Buy/Sell Buffers)
            if (in_array($type, $markupSettings)) {
                $markupValue = $request->input('conversion_rate', 0);
                Settings::set($type, $markupValue);

                $label = ($type === 'buy_rate_markup') ? 'Buy Rate Markup' : 'Sell Rate Markup';
                return back()->with('success', "{$label} updated to ₦{$markupValue}.");
            }

            // 4. Handle Structured Service Fees
            $feeStructure = [
                'fee_type' => $validated['fee_type'],
                'fixed_fee' => floatval($validated['fixed_fee'] ?? 0),
                'percentage_fee' => floatval($validated['percentage_fee'] ?? 0),
            ];

            // Ensure at least one fee component is non-zero
            if ($feeStructure['fixed_fee'] == 0 && $feeStructure['percentage_fee'] == 0) {
                return back()->withInput()->with('error', 'Please enter at least one fee value.');
            }

            Settings::set($type, json_encode($feeStructure));

            // Friendly labels for the success message
            $labels = [
                'virtual_card_topup_fee'   => 'Top Up Fee',
                'virtual_card_creation_fee' => 'Card Creation Fee',
                'virtual_card_account_fee'  => 'Account Fee',
                'withdrawal_fee'            => 'Withdrawal Fee',
            ];

            return back()->with('success', ($labels[$type] ?? 'Setting') . " updated successfully.");

        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors())->withInput()->with('error', 'Please check the form for errors.');
        } catch (\Throwable $e) {
            Log::error("Failed to save setting: {$e->getMessage()}", ['type' => $request->setting_type]);
            return back()->withInput()->with('error', 'Something went wrong. Please try again.');
        }
    }

    /**
     * Get a specific setting value (API endpoint)
     */
    public function getSetting($settingType)
    {
        try {
            $allowedSettings = [
                'virtual_card_topup_fee',
                'virtual_card_creation_fee',
                'virtual_card_account_fee',
                'dollar_conversion_rate',
            ];

            if (!in_array($settingType, $allowedSettings)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid setting type.',
                ], 400);
            }

            $value = Settings::get($settingType, 0);

            return response()->json([
                'success' => true,
                'setting_type' => $settingType,
                'value' => $value,
            ]);

        } catch (\Throwable $e) {
            Log::error('Failed to retrieve setting: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve setting.',
            ], 500);
        }
    }

    /**
     * Get all virtual card settings (API endpoint)
     */
    public function getAllSettings()
    {
        try {
            $settings = [
                'virtual_card_topup_fee' => Settings::get('virtual_card_topup_fee', 0),
                'virtual_card_creation_fee' => Settings::get('virtual_card_creation_fee', 0),
                'virtual_card_account_fee' => Settings::get('virtual_card_account_fee', 0),
                'dollar_conversion_rate' =>  Utility::getUsdMarkedUpRate(),
            ];

            return response()->json([
                'success' => true,
                'settings' => $settings,
            ]);

        } catch (\Throwable $e) {
            Log::error('Failed to retrieve all settings: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve settings.',
            ], 500);
        }
    }

    public function virtualCards()
    {
        $users = User::whereHas('virtual_cards')
            ->with('virtual_cards')
            ->select('id', 'first_name', 'last_name', 'email')
            ->get();

        return view('dashboard.card.virtual-card.users', compact('users'));
    }



    public function virtualCardDeletionRequest()
    {
        $cards = VirtualCardDeletionRequest::with(['user', 'virtual_cards'])
            ->latest()
            ->get();

        return view('dashboard.card.virtual-card.virtual-card-deletion-request', [
            'cards' => $cards
        ]);
    }




    public function deleteVirtualCardRequest($id)
    {
        $request = VirtualCardDeletionRequest::find($id);

        if (!$request) {
            return redirect()->back()->with('error', 'Virtual card deletion request not found.');
        }

        // Update status instead of deleting
        $request->update(['status' => 'processed']);

        // Send notification to the user
        $user = $request->user;
        if ($user) {
            $user->notify(new VirtualCardDeletionProcessedNotification($request));
        }

        return redirect()->back()->with('success', 'Virtual card deletion request marked as processed successfully.');
    }





    public function virtualCardsTransactions($userId)
    {
        // Get the user and their virtual cards
        $user = User::with('virtual_cards')->select('id', 'first_name', 'last_name', 'email')->findOrFail($userId);

        $strowalletService = new StrollWalletService();

        # Fetch transactions for each card
        $cardsWithTransactions = $user->virtual_cards->map(function ($card) use ($strowalletService) {
            $transactionsResponse = $strowalletService->getCardTransactions($card->card_id);

            return [
                'card' => $card,
                'transactions' => $transactionsResponse['data'] ?? [],
                'transactions_success' => $transactionsResponse['success'] ?? false,
                'message' => $transactionsResponse['message'] ?? ''
            ];
        });

        return view('dashboard.card.virtual-card.transactions', [
            'user' => $user,
            'cardsWithTransactions' => $cardsWithTransactions
        ]);
    }




}
