<?php

namespace App\Http\Controllers\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminActivityLog;
use App\Models\Settings;
use App\Services\KoraPayService;
use App\Services\PaymentVendingService;
use App\Services\VendingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class ProviderManagementController extends Controller
{
    /**
     * Authoritative server-side allowlist of multi-provider domains and their supported providers.
     * Single-provider domains (Virtual Cards, Crypto, Gift Cards, KYC, Airtime-to-Cash) are intentionally omitted.
     */
    public const DOMAINS = [
        'payment' => [
            'label'       => 'Wallet, Virtual Accounts & Bank Transfers',
            'setting_key' => 'preferred_provider',
            'default'     => 'safehaven',
            'providers'   => [
                'safehaven' => 'Safe Haven MFB',
                'nomba'     => 'Nomba',
                'korapay'   => 'KoraPay',
            ],
        ],
        'bills' => [
            'label'       => 'Bill Payments & VTU (Airtime, Data, Electricity, Cable)',
            'setting_key' => 'preferred_bill_provider',
            'default'     => 'vtpass',
            'providers'   => [
                'vtpass'    => 'VTpass',
                'safehaven' => 'Safe Haven Bills',
            ],
        ],
    ];

    public function index(Request $request): View|JsonResponse
    {
        $domains = [];
        foreach (self::DOMAINS as $domainKey => $meta) {
            $current = strtolower((string) Settings::get($meta['setting_key'], $meta['default']));
            if (!array_key_exists($current, $meta['providers'])) {
                $current = $meta['default'];
            }

            $domains[$domainKey] = [
                'key'       => $domainKey,
                'label'     => $meta['label'],
                'current'   => $current,
                'providers' => $meta['providers'],
            ];
        }

        $koraPayVbaBanks = KoraPayService::SUPPORTED_VBA_BANKS;
        $currentKoraPayBank = (string) Settings::get('korapay_vba_bank_code', (string) config('services.korapay.vba_bank_code', '070'));

        if ($request->expectsJson()) {
            return response()->json([
                'status'  => true,
                'message' => 'Provider configuration retrieved successfully',
                'data'    => $domains,
                'korapay' => [
                    'vba_bank_code' => $currentKoraPayBank,
                    'supported_banks' => $koraPayVbaBanks,
                ],
            ]);
        }

        return view('dashboard.providers.index', compact('domains', 'koraPayVbaBanks', 'currentKoraPayBank'));
    }

    public function update(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'domain'                 => ['required', 'string', 'in:' . implode(',', array_keys(self::DOMAINS))],
            'provider'               => ['required', 'string'],
            'korapay_vba_bank_code'  => ['nullable', 'string', 'in:' . implode(',', array_keys(KoraPayService::SUPPORTED_VBA_BANKS))],
        ]);

        $domainKey = $validated['domain'];
        $newProvider = strtolower(trim($validated['provider']));
        $domainMeta = self::DOMAINS[$domainKey];

        // Double-check against both the controller registry and the domain service allowlist
        $serviceAllowlist = match ($domainKey) {
            'payment' => array_keys(PaymentVendingService::PROVIDERS),
            'bills'   => array_keys(VendingService::PROVIDERS),
            default   => [],
        };

        if (
            !array_key_exists($newProvider, $domainMeta['providers']) ||
            !in_array($newProvider, $serviceAllowlist, true)
        ) {
            if ($request->expectsJson()) {
                return response()->json([
                    'status'  => false,
                    'message' => "Provider [{$newProvider}] is not allowlisted for domain [{$domainKey}].",
                ], 422);
            }

            return back()->withErrors(['provider' => "Provider [{$newProvider}] is not supported for {$domainMeta['label']}."]);
        }

        $previousProvider = strtolower((string) Settings::get($domainMeta['setting_key'], $domainMeta['default']));

        Settings::set($domainMeta['setting_key'], $newProvider);

        if ($domainKey === 'payment' && $newProvider === 'korapay' && !empty($validated['korapay_vba_bank_code'])) {
            Settings::set('korapay_vba_bank_code', $validated['korapay_vba_bank_code']);
        }

        $admin = Auth::guard('admin')->user();
        AdminActivityLog::create([
            'user_id'     => $admin?->id,
            'activity'    => 'provider_switched',
            'description' => sprintf(
                'Switched [%s] provider from [%s] to [%s] (applies to new operations only).',
                $domainKey,
                $previousProvider,
                $newProvider
            ),
            'page_url'    => $request->fullUrl(),
            'ip_address'  => $request->ip(),
            'user_agent'  => substr((string) $request->userAgent(), 0, 255),
            'properties'  => json_encode([
                'domain'            => $domainKey,
                'previous_provider' => $previousProvider,
                'new_provider'      => $newProvider,
            ]),
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'status'  => true,
                'message' => 'Provider updated successfully.',
                'data'    => [
                    'domain'            => $domainKey,
                    'previous_provider' => $previousProvider,
                    'new_provider'      => $newProvider,
                ],
            ]);
        }

        return redirect()->route('admin.providers.index')
            ->with('success', "{$domainMeta['label']} provider switched to {$domainMeta['providers'][$newProvider]}.");
    }
}
