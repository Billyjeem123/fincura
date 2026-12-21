# Fincura — Comprehensive Project Knowledge & Architecture Reference

> **Last Updated:** 2026-12-21  
> **Workspace:** `C:\laragon\www\Fincura`  
> **GitHub Repository:** `https://github.com/Billyjeem123/fincura.git`  
> **Purpose:** Authoritative architectural, domain, data, provider-integration, security, and CI/CD reference for **Fincura**.

---

## 1. Project Purpose & Approved Business Scope

### 1.1 Business & User Perspective
**Fincura** is a standalone Nigerian fintech and digital payments platform (Laravel 10 REST API + Blade Admin Dashboard). Customers hold **NGN** and **USDT (TRC20)** wallets and transact across:
- **Wallet & Bank Transfers:** Virtual account funding, external NGN bank transfers/withdrawals, in-app P2P wallet transfers, beneficiaries, and PDF/in-app transaction history across **Safe Haven MFB**, **Nomba**, and **KoraPay**.
- **Bill Payments (VTU & Utilities):** Airtime, mobile data, cable TV, electricity, education pins (JAMB/WAEC), broadband (Spectranet/Smile), and international airtime across **VTpass** and **Safe Haven VAS**.
- **Airtime-to-Cash:** PIN-verified user submission with **deferred wallet credit** — wallets are credited only after an administrator reviews transfer proof and approves the request.
- **Betting Wallet Funding:** Account verification and funding via **NC Wallet**.
- **Crypto & USDT:** TRC20 USDT wallets, transfers, FX buy/sell rates (**Strowallet**), and manual **OTC Crypto-to-Cash** selling with admin review and settlement.
- **USD Virtual Cards:** Cardholder KYC onboarding, USD card issuance, NGN/USDT card funding, withdrawals, freeze/unfreeze, and deletion workflows (**Strowallet / ZiiroPay**).
- **Gift Cards:** Customer gift-card selling (admin-reviewed proof & payout) and international gift-card purchasing (**Reloadly**).
- **Identity Verification & Compliance:** 3-tier KYC (`tier_1`, `tier_2`, `tier_3`) via **Dojah** (BVN/NIN/Driver's License) and **Safe Haven** sub-account identity verification, daily & balance limits, new-device 24-hour caps, and automated fraud checks.
- **Growth & Communications:** Referrals & first-deposit rewards, promotional banners, announcements, Firebase Cloud Messaging (FCM) push notifications, and mass email broadcasts.

> **Standalone Platform:** All legacy white-label multi-brand branches and out-of-scope modules (Paystack, 9PSB, Eversend, Wakanow Flights, Redbiller, Sotel eSIM, Recharge E-PIN printing, OpenAI/Tesseract AI Assistant, Physical Naira Cards, Bulk SMS, and `restricted_*` legacy migration tables) have been removed from active branches and archived solely on the read-only `out-of-scope-features` branch.

---

### 1.2 Feature & Module Inventory (End-to-End)

| Module | End-to-End Flow | Primary Providers / Services |
| :--- | :--- | :--- |
| **Authentication & Device Security** | User registration, email OTP verification, password login (`throttle:login`), PIN login (`throttle:5,1`), password/PIN reset, FCM token registration, account deletion workflow. Login provisions a TRC20 USDT wallet (`StroUsdtService`). New devices are tracked in `user_devices` with a 24-hour transaction cap lifted hourly by `devices:lift-restrictions`. `User::$hidden` strips `password`, `pin`, `otp`, and `remember_token` from serialization. | `UserService`, `StroUsdtService`, `ActivityTracker`, `AccountDeletionController` |
| **KYC & Account Tiers** | 3-tier system (`tier_1`, `tier_2`, `tier_3`) enforcing `daily_limit` and max `wallet_balance` (`tiers` table). BVN/NIN/Driver's License verification via Dojah API + fail-closed `DojahWebhookController`. Tier 1 BVN verification dispatches virtual account provisioning (`UserVerifiedForNomba` + queued `CreateKoraPayVirtualAccountJob`) and Safe Haven 3-step sub-account onboarding. | `KycController`, `SafeHavenController`, `DojahService`, `SafeHavenKYCVerificationService`, `DojahWebhookController`, `CreateKoraPayVirtualAccountJob` |
| **Wallets & Virtual Accounts** | Each user has an NGN `Wallet` (`wallets.amount` `DECIMAL(20,2) UNSIGNED`) and a TRC20 `UsdtWallet`. Permanent NGN virtual accounts (`virtual_accounts`, unique per `(user_id, provider)`) are managed via `VirtualAccountManager` (`safehaven`, `nomba`, `korapay`). Inbound deposits verify webhook signatures fail-closed, enforce tier balance caps (locking wallet on overflow), deduct platform deposit charges, record exact `amount_before`/`amount_after` ledger entries, credit first-deposit referral bonuses, fire `PushNotificationEvent`, and send HTML emails extending `email.main`. | `SafeHavenApiService`, `SafeHavenWebhookController`, `NombaService`, `NombaWebhookController`, `KoraPayService`, `KoraPayWebhookController`, `VirtualAccountManager` |
| **Bank Transfers & In-App P2P** | **Multi-Provider External Transfers:** Lazy-resolved via `PaymentVendingService` (`PaymentProviderInterface` across `safehaven`, `nomba`, `korapay`) and exposed on `/api/payment/transfer/banks`, `/resolve-account`, and `/bank` (`UnifiedTransferController`) plus provider routes. Enforces `idempotency:true`, `throttle:5,1`, PIN verification, `TransactionLog::checkLimits()`, 3-phase locked pre-debit → external HTTP call outside DB lock → deterministic resolution (`200` success; definitive `4xx` rejection refunds atomically; `5xx`/timeout stays `processing` for webhook or `korapay:reconcile-payouts` reconciliation — never blind-refunded).<br>**In-App P2P (`SecureInAppTransferController`):** Sorted dual-wallet `lockForUpdate()`, PIN check, `FraudDetectionService`, and atomic debit/credit ledger entries. | `PaymentVendingService`, `UnifiedTransferController`, `SafeHavenTransferController`, `NombaTransferController`, `NombaWalletTransferService`, `KoraPayController`, `KoraPayService`, `SecureInAppTransferController` |
| **Bill Payments (VTU / Utilities)** | Airtime, mobile data, cable TV, electricity, education (JAMB/WAEC), broadband (Spectranet/Smile), and international airtime. Lazy-resolved via `VendingService` (`preferred_bill_provider`: `vtpass`, `safehaven`, `reloadly`). Reconciled every minute (`ProcessPendingBillTransaction`) and via fail-closed `VTpassWebhookController`. | `BillController`, `VendingService`, `VtPassService`, `VTpassWebhookService`, `SafeHavenBillService`, `ReloadlyService` |
| **Airtime-to-Cash** | Users fetch active `NetworkProvider` rates, verify transaction PIN upfront (`submitRequest`), and submit transfer proof (`airtime_to_cash`, status `pending` — **no immediate wallet credit**). Admins verify proof and call `approveTransfer`, which locks the `AirtimeToCash` row and `Wallet` with `lockForUpdate()`, computes `bcmath` payout, prevents double-approval, and writes `TransactionLog` (`amount_before`/`amount_after`). | `Admin\NetworkProviderController` |
| **Betting Wallet Funding** | Account verification and betting wallet funding via `BettingVendingService` (`ncwallet`). Computes platform fee server-side (`PaymentServiceCharges`, ignoring client-supplied `charge`), locks wallet only during pre-debit and finalization (external HTTP call runs outside DB lock), refunds only on definitive `4xx` rejection, and leaves `5xx`/timeouts `pending` for reconciliation. | `BettingVendingController`, `BettingVendingService`, `NCWalletController`, `BettingService`, `BettingSettlementService` |
| **USD Virtual Cards** | Gated by `tier:tier_2` + `strowallet.kyc.check`. Cardholder KYC, USD virtual card creation, NGN/USDT funding, card withdrawal, freeze/unfreeze, transaction history, and deletion requests. Master USD float monitored by `ZiiroPayWalletService`. | `StrollWalletController`, `StrollWalletService`, `StrollWalletSettlementService`, `ZiiroPayWalletService`, `StrollWalletWebhookController` |
| **USDT Wallet & OTC Crypto** | TRC20 USDT address provisioning, inbound deposit webhook crediting, outbound USDT transfers (`sendUsdt`), FX rates, and manual OTC crypto sell submissions (`crypto_providers`, `crypto_transactions`, `user_crypto_settings`) with admin approval/rejection. | `StroUsdtController`, `StroUsdtService`, `UsdtConversionService`, `CryptoController`, `CryptoService`, `Admin\CryptoController` |
| **Gift Cards** | Manual gift-card selling (`GiftCardCategory` → `GiftCardList` → `GiftCard`) with locked, idempotent admin payout confirmation (`GiftCardService::confirmPayment` locks both `GiftCard` and `Wallet` inside `DB::transaction`) plus Reloadly gift-card purchasing via `BillController`. | `GiftCardController`, `GiftCardService`, `Admin\GiftCardCategoryController`, `ReloadlyService` |
| **Referrals, Comms & Statements** | Referral codes/stats/rewards (`ReferralService`), active banners (`BannerController`), announcements, FCM push notifications (`FCMService`, DB-encrypted credentials via `FirebaseCredentialsService`), mass email, and DomPDF transaction statements. | `Referrral\ReferralController`, `ReferralService`, `BannerController`, `NotificationController`, `FCMService`, `FirebaseCredentialsService` |
| **Admin Dashboard & Manage Providers** | Blade + Bootstrap 5 + DataTables admin suite (`/admin/*`) protected by `admin.auth` (enforcing `is_active` check on every request) and `admin.permission:*` RBAC middleware. Includes centralized **Manage Providers** (`GET /admin/providers`, `POST /admin/providers/update`) with strict allowlist validation and `AdminActivityLog` audit trails, treasury revenue sweeps, user disbursements, financial discrepancy resolution, fraud monitoring, and webhook event inspection. | `ProviderManagementController`, `AdminController`, `AdminWalletTransactionController`, `SafeHavenRevenueSweepService`, `SafeHavenDisbursementService` |

---

## 2. Codebase Architecture & Multi-Provider Design

### 2.1 Tech Stack & Runtime
- **Runtime & Framework:** PHP `^8.1` (Composer platform pinned to `8.2.28` for seamless PHP 8.2 / 8.3 / 8.4 compatibility), **Laravel `^10.0`**, `ext-bcmath`, `ext-curl`, `ext-zip`, `ext-zlib`, `ext-mbstring`.
- **Auth & RBAC:** `laravel/sanctum` `^3.2` (customer Bearer tokens), custom `admin` guard + `EnsureAdminPermission` (`admin.permission:*`) backed by `spatie/laravel-permission` `^6.20` and `Admin` role/permission checks.
- **Database, Cache & Queues:** MySQL (InnoDB enforced across all tables), Redis (`predis/predis` `^3.3`), Laravel Horizon (`config/horizon.php`).
- **Admin UI & PDFs:** Blade, Bootstrap 5 (Hyper), `yajra/laravel-datatables-oracle` `^10.0`, `barryvdh/laravel-dompdf` `^3.1`, `intervention/image` `^3.11`.
- **Push Notifications & HTTP:** `kreait/firebase-php` `^7.19`, `laravel-notification-channels/fcm` `^3.0`, `guzzlehttp/guzzle` `^7.2`.

### 2.2 Lazy Multi-Provider Routing & Normalization
Multi-provider domains never eagerly inject all provider services in constructors. Instead, routers hold an allowlisted `PROVIDERS` constant map and resolve only the active provider via `app($class)`:
- **Payments (`App\Services\PaymentVendingService` + `App\Contracts\PaymentProviderInterface`):**
  - Allowlist: `safehaven`, `nomba`, `korapay` (configured via `Settings::get('preferred_provider', 'safehaven')`).
  - Normalized bank list schema: `['name', 'code', 'logo']`.
  - Normalized account enquiry schema: `['account_number', 'account_name', 'bank_code']`.
  - Provider switching affects **new** operations only; in-flight transactions reconcile against their persisted `provider` column / provider transaction table.
- **Bills (`App\Services\VendingService`):**
  - Allowlist: `vtpass`, `safehaven`, `reloadly` (configured via `Settings::get('preferred_bill_provider', 'vtpass')`).
- **Centralized Admin Management (`ProviderManagementController`):**
  - `GET /admin/providers` and `POST /admin/providers/update` (`admin.auth` + `admin.permission:manage settings` + CSRF).
  - Validates domain and provider keys against server-side allowlists, configures KoraPay NGN VBA `bank_code` (`Settings::get('korapay_vba_bank_code')`, while keeping API secrets strictly in `.env`), and records immutable `AdminActivityLog` entries (`user_id`, `activity`, `description`, `properties`, `ip_address`, `user_agent`).

### 2.3 Financial Integrity & Security Standards
1. **3-Phase Transfer & Vending Execution:**
   - **Phase 1:** Short `DB::transaction()` acquiring `Wallet::where('user_id', ...)->lockForUpdate()`, verifying sufficient balance with `bccomp()`, debiting `bcsub()`, and creating `pending` `TransactionLog` (`amount_before`, `amount_after`) + provider transaction row.
   - **Phase 2:** External HTTP call executed **outside** the DB transaction so row locks are never held across network timeouts.
   - **Phase 3:** `200` marks `successful`; definitive pre-submission/`4xx` rejection refunds atomically inside a locked `DB::transaction()`; `5xx`, network timeouts, or ambiguous responses stay `processing`/`pending` for background reconciliation (`korapay:reconcile-payouts`, `ProcessPendingBillTransaction`, or verified webhooks) — **never blind-refunded**.
2. **Fail-Closed Webhooks & Replay Protection:**
   - `KoraPayWebhookController`: Verifies HMAC-SHA256 of JSON `data` object using `services.korapay.secret_key` against `x-korapay-signature` (`hash_equals`); rejects `401`/`500` if missing or unconfigured; deduplicates via `payment_webhook_events`.
   - `NombaWebhookController`: Fail-closed HMAC-SHA256 signature verification + ±300-second timestamp replay window.
   - `SafeHavenWebhookController`: Secret token + optional IP allowlist + `payment_webhook_events` transactional inbox.
   - `DojahWebhookController` & `VTpassWebhookController`: Fail-closed HMAC/secret verification (rejecting `401`/`503` when unconfigured or invalid).
3. **`config:cache` & Secret Redaction Discipline:**
   - Zero `env()` or `getenv()` calls exist inside `app/` or `routes/` (enforced by automated test `test_no_direct_env_or_getenv_calls_exist_in_app_or_routes_for_config_cache_safety`).
   - `TransactionLog` automatically strips sensitive request keys (`pin`, `transaction_pin`, `password`, `otp`, `cvv`, `secret_key`, etc.) before persisting `payload`, while dedicated daily channels (`payment`, `korapay`, `bills`, `fraud`, `kyc`, `reconcile`, `virtual_cards`, `usdt`) isolate operational logs.

---

## 3. Data Layer & Scheduled Tasks

### 3.1 Core Models & Tables
- **Users, Auth, KYC & Audit:** `User` (`users`), `Admin` (`admins`), `AdminRole` (`roles`), `UserDevice` (`user_devices`), `Kyc` (`kyc`), `SafeHavenIdentityVerification`, `Tier` (`tiers`), `FraudCheck` (`fraud_checks`), `UserActivityLog` (`user_activity_logs`), `AdminActivityLog` (`admin_activity_logs`), `AccountDeletionRequest` (`account_deletion_requests`).
- **Wallets, Banking & Webhooks:** `Wallet` (`wallets`), `VirtualAccount` (`virtual_accounts`), `TransactionLog` (`transaction_logs`), `SafeHavenTransaction` (`safe_haven_transactions`), `NombaCustomer`, `NombaTransaction` (`nomba_transactions`), `KoraPayTransaction` (`korapay_transactions`), `TransferRecipient`, `Beneficiary`, and `payment_webhook_events` (`UNIQUE(provider, event_key)`).
- **Fees, Treasury & Discrepancies:** `TransactionFee`, `PlatformFee`, `PlatformRevenue`, `PaymentServiceCharges`, `FinancialDiscrepancy`.
- **Virtual Cards, Crypto, Bills, Gift Cards & Comms:** `VirtualCard`, `UserVirtualCard`, `VirtualCardDeletionRequest`, `CardTransaction`, `UsdtWallet`, `UsdtTransaction`, `CryptoProvider`, `CryptoTransaction`, `UserCryptoSetting`, `GiftCardCategory`, `GiftCardList`, `GiftCard`, `NetworkProvider`, `AirtimeToCash`, `Referral`, `ReferralReward`, `Settings`, `Banner`, `Announcement`, `BroadcastMessage`.

### 3.2 Active Scheduled Tasks (`app/Console/Kernel.php`)
- `ProcessPendingBillTransaction` — `everyMinute()` (reconciles pending bill/VTU transactions).
- `korapay:reconcile-payouts` — `everyFiveMinutes()->withoutOverlapping()` (`ReconcileKoraPayPayoutsCommand`: queries KoraPay `GET /transactions/{reference}` for stale `processing` payouts; finalizes `success` or atomically refunds confirmed `failed` payouts once).
- `devices:lift-restrictions` — `hourly()` (lifts 24-hour new-device transaction caps).
- `logs:archive` — `daily()` (archives daily log files).
- `strowallet:sync-pending-kyc` — `0 0,5,10,15,20 * * *` (syncs pending Strowallet virtual-card KYC records).

---

## 4. Routes, Configuration & CI/CD Pipeline

### 4.1 Route Entry Points (`RouteServiceProvider`)
- **`routes/api.php`** — Mounted at `/api` (`api` middleware + `throttle:api`; money-moving endpoints additionally enforce `auth:sanctum`, `idempotency:true`, and `throttle:5,1`).
- **`routes/admin.php`** — Mounted under `web` middleware across `local`, `staging`, `stagging`, and `production` environments (plus optional `ADMIN_DOMAIN` with `web` middleware). Protected by `admin.auth` and `admin.permission:*`.
- **`routes/web.php`** — Health check (`GET /`) and customer web password-reset form (`/password/change`). All legacy debug/test routes (`/migrate`, `/test-sync`, `/notification`) are removed.

### 4.2 Key Environment Variable Groups (`.env.example`)
- **Core App & DB:** `APP_NAME=Fincura`, `APP_ENV` (`local` | `stagging` | `production`), `APP_KEY`, `APP_DEBUG=false`, `APP_URL`, `DB_*`, `REDIS_*`, `CACHE_DRIVER`, `QUEUE_CONNECTION`, `SESSION_*`.
- **Payment Gateways:**
  - **Safe Haven:** `SAFEHAVEN_BASE_URL`, `SAFEHAVEN_CLIENT_ID`, `SAFEHAVEN_PRIVATE_KEY`, `SAFEHAVEN_DEFAULT_ACCOUNT`, `SAFEHAVEN_SWEEP_ACCOUNT`, `SAFEHAVEN_CALLBACK_URL`, `SAFEHAVEN_WEBHOOK_SECRET` (+ `storage/keys/privatekey.pem`).
  - **Nomba:** `NOMBA_BASE_URL`, `NOMBA_CLIENT_ID`, `NOMBA_CLIENT_SECRET`, `NOMBA_ACCOUNT_ID`, `NOMBA_WEBHOOK_SECRET`.
  - **KoraPay:** `KORAPAY_BASE_URL`, `KORAPAY_PUBLIC_KEY`, `KORAPAY_SECRET_KEY`, `KORAPAY_ENCRYPTION_KEY`, `KORAPAY_WEBHOOK_URL`, `KORAPAY_VBA_BANK_CODE`, `KORAPAY_TIMEOUT`.
- **Bills, Betting, Cards, Crypto, Gift Cards, KYC & Comms:** `VTPASS_*` (including `VTPASS_WEBHOOK_SECRET`), `NC_*` / `NC_WALLET_*`, `STROLLWALLET_*` / `STROWALLET_*`, `ZIROPAY_*`, `RELOADLY_*` (`RELOADLY_SANDBOX`), `DOJAH_*`, `MAIL_*`, `AWS_*`, and Firebase credentials (encrypted in `settings` via Admin Push Settings or `config/firebase.json`).

### 4.3 Regression Test Suites
Run the full security, KoraPay, and financial-integrity verification suite (uses isolated in-memory SQLite fixtures for financial-integrity tests so live/staging MySQL data is untouched):

```bash
php artisan test \
  tests/Feature/FincuraSecurityAndProviderTest.php \
  tests/Feature/KoraPayIntegrationTest.php \
  tests/Feature/FincuraFinancialIntegrityRegressionTest.php
```

### 4.4 Branching & Zero-Disruption CI/CD (`.github/workflows/main.yml`)
1. **Stage 1 (`Security & Regression Tests`):** Installs dependencies against PHP 8.2 and runs the 3 test suites above. Any test failure blocks deployment.
2. **Stage 2 (`Deploy`):** Packages a clean `.tar.gz` release in `/tmp` (strictly excluding `.env`, `.env.*`, `storage/*`, `bootstrap/cache/*.php`, `config/firebase.json`, `tests`, and `docs`) and deploys over SSH/SCP using shared repository secrets (`FINCURA_SSH_HOST`, `FINCURA_SSH_USER`, `SSH_PRIVATE_KEY` on port `21098`), differing only by target path:
   - **`stagging`** → `/home/fineeiif/stagging.fincurang.com` (`https://stagging.fincurang.com/`)
   - **`master`** → `/home/fineeiif/prod.fincurang.com` (`https://prod.fincurang.com/`)
   - **`out-of-scope-features`** → Read-only archive branch (never deployed).
