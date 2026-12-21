# Fincura

Fincura is a multi-provider digital banking, payments, crypto, virtual card, and bill-vending platform built on **Laravel 10**. It exposes a Sanctum-authenticated REST API for mobile and web clients alongside a role-protected Admin Dashboard for operations, treasury reconciliation, KYC compliance, and live provider switching.

---

## Core Capabilities

- **Wallet, Virtual Accounts & Transfers (NGN)**
  - Dedicated NGN virtual bank accounts for automated wallet funding.
  - External bank transfers (payouts), bank list lookup, and account name resolution.
  - Secure in-app wallet-to-wallet transfers and saved beneficiaries.
  - Multi-provider banking rail with lazy container resolution across **Safe Haven MFB**, **Nomba**, and **KoraPay**.
- **Bill Payments, VTU & Airtime-to-Cash**
  - Airtime (local & international), mobile data, broadband (Smile/Spectranet), electricity, cable TV, and exam PINs (WAEC/JAMB) routed lazily across **VTpass** and **Safe Haven Bills**.
  - Proof-verified **Airtime-to-Cash** workflow (PIN-verified user submission with deferred wallet settlement upon admin proof verification and approval).
  - Betting wallet funding via **NC Wallet**.
- **Crypto & Crypto-to-Cash**
  - Automated **USDT** wallets, deposits, transfers, USD virtual-card funding, and instant USDT → NGN conversions via **Strowallet**.
  - Admin-managed OTC crypto-to-cash settlement workflow.
- **USD Virtual Cards**
  - Virtual card issuance, funding, withdrawals, freeze/unfreeze, transaction webhooks, and card deletion lifecycle powered by **Strowallet / ZiiroPay**.
- **Gift Cards**
  - Sell gift cards (user proof upload with locked admin evaluation and payout) and buy gift cards via **Reloadly**.
- **Identity Verification & Tiered Compliance**
  - Tier 1–3 KYC onboarding (BVN, NIN, Driver's License, Passport/Address verification) powered by **Dojah** and **Safe Haven Identity**.
  - Automated Tier 1 BVN virtual-account provisioning, per-tier daily debit limits, max wallet balance enforcement (automatic wallet lock on breach), and 24-hour new-device velocity limits.
- **Engagement & Admin Operations**
  - First-deposit referral rewards, in-app banners, popup announcements, mass email, and Firebase Cloud Messaging (FCM) push notifications.
  - Centralized **Manage Providers** (`/admin/providers`), treasury revenue sweeps, financial discrepancy tracking, webhook event inbox/replay, fraud monitoring, and immutable admin/user activity logs.

---

## Architecture & Financial-Integrity Controls

- **Lazy Multi-Provider Routing:** `PaymentVendingService` (`safehaven`, `nomba`, `korapay`) and `VendingService` (`vtpass`, `safehaven`) resolve only the active allowlisted provider via `app($class)` on demand — inactive providers are never instantiated, and provider switches apply strictly to **new** operations while in-flight transactions reconcile against their original provider.
- **Concurrency & Decimal Safety:** All balance mutations run inside `DB::transaction()` with row-level `lockForUpdate()`, unsigned `DECIMAL` balances, `bcmath` arithmetic, and an unbroken `amount_before` → `amount_after` audit trail in `transaction_logs` (including dedicated `credit` refund entries).
- **No Blind Timeout Refunds:** External HTTP calls execute outside database locks. Provider timeouts and HTTP `5xx`/`429` responses fail closed and remain `processing` for webhook or scheduled cron reconciliation (`korapay:reconcile-payouts`, `safehaven:reconcile-wallets`, `ProcessPendingBillTransaction`).
- **Fail-Closed Webhooks:** Dojah (`X-Dojah-Signature`), VTpass (`X-VTpass-Webhook-Secret`), Nomba (HMAC + ±5-minute timestamp replay window), Strowallet (`verify.strowallet`), Safe Haven, and KoraPay (`x-korapay-signature` HMAC of `data` + direct API re-verification) all fail closed using constant-time `hash_equals()` and deduplicate via `payment_webhook_events`.
- **`config:cache` Safe:** Zero runtime `env()` or `getenv()` calls exist inside `app/` or `routes/`; all configuration flows through `config/*.php`.

---

## Tech Stack

- **Runtime & Framework:** PHP 8.1+ / 8.2, Laravel 10
- **Database:** MySQL 8+ (InnoDB)
- **Auth & RBAC:** Laravel Sanctum (API), Session + 2FA (`admin` guard), Spatie Laravel Permission
- **Queues, Cache & Notifications:** Laravel Queues (`database` / `redis`), Firebase Admin SDK & FCM, Laravel Mail (`email.main` Blade layout), DomPDF
- **Admin UI:** Blade, Bootstrap, Yajra DataTables, Vite

---

## Local Setup

1. **Install dependencies**
   ```bash
   composer install
   npm install
   ```

2. **Configure environment**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```
   Update `.env` with your local MySQL `DB_*` credentials (`APP_NAME=Fincura`, `DB_DATABASE=fincura`) and sandbox provider keys (`SAFEHAVEN_*`, `NOMBA_*`, `KORAPAY_*`, `VTPASS_*`, `DOJAH_*`, `STROLLWALLET_*`). Place your Firebase service account at `config/firebase.json` (gitignored) if testing FCM locally.

3. **Run migrations & seeders**
   ```bash
   php artisan migrate --seed
   ```

4. **Build frontend assets & run**
   ```bash
   npm run build
   php artisan serve
   ```
   Run a queue worker alongside the web server for async virtual-account provisioning, sweeps, and notifications:
   ```bash
   php artisan queue:work --queue=default,bills
   ```

---

## Key Route Groups

### Customer API (`/api/*`)
- `/api/auth/*` — Registration, login, PIN login, OTP verification, password & PIN reset
- `/api/payment/transfer/banks`, `/resolve-account`, `/bank` — Unified multi-provider bank list, account lookup, and bank payout
- `/api/payment/in-app-transfer` — Locked in-app wallet transfer
- `/api/bill/*` — Airtime, data, cable TV, electricity, broadband, exam PINs, international airtime, and Reloadly gift cards
- `/api/airtime-to-cash/*` — Proof-based airtime-to-cash requests
- `/api/strollwallet/*` — USD virtual cards and automated USDT wallets/conversions
- `/api/crypto/*` — OTC crypto-to-cash providers, sell requests, and settlement settings
- `/api/giftcards/*` — Gift card categories and sell submissions
- `/api/kyc/*` — Tier 1–3 KYC verification & Safe Haven sub-account onboarding
- `/api/transaction/*`, `/api/beneficiary/*`, `/api/referral/*`, `/api/notification/*`

### Webhooks (`/api/webhook/*` & `/api/webhooks/card/*`)
- `POST /api/webhook/safehaven/{token?}`
- `POST /api/webhook/nomba`
- `POST /api/webhook/korapay`
- `POST /api/webhook/verify-vtu-bills` (VTpass)
- `POST /api/webhook/kyc` (Dojah)
- `POST /api/webhook/virtual-card` & `/api/webhooks/card/*` (Strowallet)

### Admin Dashboard (`/admin/*`)
- `/admin` — Executive metrics, inflow/outflow, and daily operations
- `/admin/providers` — **Manage Providers** (live allowlisted switching for Payment & Bills + KoraPay NGN VBA bank selection with `AdminActivityLog` auditing)
- `/admin/revenue-sweeps/*` & `/admin/user-disbursements/*` — Treasury sweeps, payouts, and discrepancy resolution

---

## Testing

Run the security, KoraPay, and financial-integrity regression suites (uses an isolated in-memory SQLite database for financial-integrity tests so local/staging MySQL data is never touched):

```bash
php artisan test \
  tests/Feature/FincuraSecurityAndProviderTest.php \
  tests/Feature/KoraPayIntegrationTest.php \
  tests/Feature/FincuraFinancialIntegrityRegressionTest.php
```

---

## Branching & CI/CD Deployment (`.github/workflows/main.yml`)

Deployments run a mandatory automated test gate before packaging an atomic release archive (`.env`, `storage/*`, and `config/firebase.json` are strictly excluded so server secrets and user uploads are never overwritten):

- **`stagging`** → Deploys exclusively to **`https://stagging.fincurang.com/`** (`/home/fineeiif/stagging.fincurang.com`) for QA and integration verification.
- **`master`** → Deploys exclusively to **`https://prod.fincurang.com/`** (`/home/fineeiif/prod.fincurang.com`) once `stagging` is verified and merged.
- **`out-of-scope-features`** → Read-only archive branch preserving decommissioned legacy modules.
