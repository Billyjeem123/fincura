# Bilpay — Comprehensive Project Knowledge & Codebase Audit

> **Last Audited:** 2026-11-28  
> **Repository:** `c:\laragon\www\Bilpay`  
> **Purpose:** Persistent architectural, domain, data, integration, and gotcha reference for future development and maintenance.

---

## 1. Project Purpose & Core Features

### 1.1 Business & User Perspective
**Bilpay** is a multi-service Nigerian fintech and digital payments super-app backend (Laravel 10 REST API + Blade Admin Dashboard). It serves mobile/web end users who maintain **NGN** and **USDT (TRC20)** wallets and transact across banking transfers, utility bill payments, USD virtual cards, physical Naira cards, betting wallet funding, flight booking/ticketing, international eSIMs, gift cards, OTC crypto selling, airtime-to-cash, recharge e-PINs, bulk SMS, and an AI-powered natural-language assistant.

**White-Label / Multi-Brand Deployment:** A single codebase powers multiple branded deployments via Git branch-to-server CI/CD (`.github/workflows/main.yml`):
- `master` → Bilpay Staging (FTP)
- `davypay` → DavyPay
- `zappapay` → ZappaPay
- `billvault` → BillVault (has brand-specific migration balance reconciliation)
- `kobo` → KoboVault
- `fincura` → Fincura (has brand-specific SafeHaven OTP bypass)

Some brand behaviors are branched by `config('app.name')` (e.g., UI primary theme color for `BillPay`, OTP bypass for `Fincura`, initial migration transfer for `BillVault`).

---

### 1.2 Complete Feature & Module Inventory (End-to-End)

| Module | End-to-End Flow | Primary Providers / Services |
| :--- | :--- | :--- |
| **Authentication & Device Security** | User registration, email OTP verification, password login (`throttle:login`), PIN login (`throttle:5,1`), password/PIN reset, FCM token registration, account deletion request workflow. Login auto-provisions a USDT wallet via `StroUsdtService`. New devices are tracked in `user_devices` with a 24-hour transaction limit lifted hourly by `devices:lift-restrictions`. | `UserService`, `StroUsdtService`, `ActivityTracker`, `AccountDeletionController` |
| **KYC & Account Tiers** | 3-tier system (`tier_1`, `tier_2`, `tier_3`) controlling `daily_limit` and max `wallet_balance` (`tiers` table). Users verify BVN/NIN/Driver's License via Dojah API or Dojah webhooks, or SafeHaven 3-step identity + OTP verification (`initiateIdentityVerification` → `validateIdentityVerification` → `createSubAccount`). Tier upgrades unlock wallets previously locked for exceeding balance caps. | `KycController`, `SafeHavenController`, `DojahService`, `SafeHavenKYCVerificationService`, `NinePSBKYCVerificationService`, `DojahWebhookController` |
| **Wallets & Virtual Accounts** | Each user has an NGN `Wallet` (`wallets.amount` unsigned `DECIMAL(20,2)`) and a TRC20 `UsdtWallet` (`usdt_wallets.balance` `DECIMAL(x,8)`). Users receive permanent NGN virtual accounts (`virtual_accounts`, unique per `(user_id, provider)`) routed by `Settings::get('preferred_provider')`. Inbound deposits credit the user's wallet, deduct configured deposit fees, enforce tier balance limits, trigger referral rewards, and (in SafeHaven isolated mode) absorb provider deposit fees. | **Primary:** SafeHaven MFB (`SafeHavenApiService`, `SafeHavenWebhookController`)<br>**Alt/Legacy:** Nomba, Paystack, 9PSB, `VirtualAccountManager` |
| **Bank Transfers & In-App P2P** | **External Bank Transfers (SafeHaven primary):** Rate limit → idempotency check → wallet lock → PIN check → `TransactionLog::checkLimits()` → flat fee lookup → `nameEnquiry` → Phase 1 atomic pre-debit (`lockForUpdate()`) → Phase 2 external transfer API → Phase 3 resolve (`200` success + revenue sweep; `4xx` instant refund; `5xx`/timeout stays `processing` for webhook reconciliation).<br>**In-App P2P (`SecureInAppTransferController`):** PIN + wallet lock + deadlock-safe sorted dual-wallet `lockForUpdate()` + 1-min duplicate check + `FraudDetectionService` + atomic debit/credit + dual `TransactionLog` records. | `SafeHavenTransferController`, `SecureInAppTransferController`, `NombaTransferController`, `PaystackTransferController`, `NinePsbTransferController`, `NombaWalletTransferController` |
| **Bill Payments (VTU / Utilities)** | Airtime, data, cable TV (DSTV/GOTv/StarTimes/ShowMax), electricity (10 DISCOs), education (JAMB/WAEC), broadband (Spectranet/Smile), international airtime, and Reloadly gift cards. PIN verification → wallet debit → vending → background reconciliation every minute (`ProcessPendingBillTransaction`) and VTpass webhooks (`VTpassWebhookService`). Failed VTpass transactions trigger SafeHaven revenue reversal (`SafeHavenVtPassReversalService`). | `BillController`, `VendingService`, `VtPassService`, `VTpassWebhookService`, `ReloadlyService`, `SafeHavenBillService`, `NinePSBBILLService` |
| **Betting Wallet Funding** | Account lookup and wallet funding for Nigerian betting platforms. Routed via `BettingVendingService` to NCWallet (default) or Redbiller. Locks wallet, checks PIN/limits, debits `amount + PaymentServiceCharges('betting')`, vends, logs `PlatformRevenue`, and dispatches `ProcessSafeHavenBettingRevenueSweepJob`. | `BettingVendingController`, `NCWalletController`, `BettingController`, `BettingVerificationController`, `BettingSettlementService` |
| **USD Virtual Cards** | Gated by `tier:tier_2` + `strowallet.kyc.check`. Users submit KYC (with deterministic preset address from `HasAddressVerification`), create USD cards, fund from NGN wallet or USDT wallet, withdraw back to wallet, freeze/unfreeze, view transactions, and request card deletion. Master USD float monitored by `ZiiroPayWalletService` with low-balance admin email alerts. Legacy Eversend card endpoints exist behind `tier:tier_3`. | `StrollWalletController`, `StrollWalletService` (calls ZiiroPay `/bitvcard`), `StrollWalletSettlementService`, `ZiiroPayWalletService`, `EversendCardController` |
| **Physical & Virtual Naira Cards** | Gated by `tier:tier_3`. Create Naira cards, view card details/history, change/reset PIN, enable 2FA, raise disputes, update status, set delivery address & state-based delivery fees (`delivery_fees`). Real-time card authorization (`APPROVE: YES/NO`), transaction debit, and refund handled via webhooks. | `CardController`, `CardService`, `CardWebhookService`, `CardWebhookController` |
| **USDT Wallet & FX Conversion** | TRC20 USDT address generation, inbound deposit crediting via webhook, outbound USDT transfer (`sendUsdt` with `UsdtTransaction::lockForUpdate()`), live buy/sell rates (`Utility::getAppBuyRate()`/`getAppSellRate()`), card funding from USDT (`fundFromUsdt`), and USDT↔NGN conversion (`UsdtConversionService` — **currently disabled in `convertCurrency()`**, implementation in `convertCurrency001()`). | `StroUsdtController`, `StroUsdtService`, `UsdtConversionService` |
| **OTC Crypto Selling** | Users view admin-configured crypto providers (`crypto_providers` with wallet addresses, QR codes, rates, minimums), configure payout preference (`user_crypto_settings`: `in_app` vs `external_bank`), and submit sell orders with proof image (`crypto_transactions`). Admins manually approve/reject payouts. | `CryptoController`, `CryptoSettingController`, `CryptoService`, `Admin\CryptoController` |
| **Gift Card Trading (P2P)** | Users browse `GiftCardCategory` → `GiftCardList` (rates) and submit gift card codes/images (`gift_cards`). Admins manually approve/reject and credit user wallets. | `GiftCardController`, `GiftCardService`, `Admin\GiftCardCategoryController` |
| **Flight Booking & Ticketing** | Airport search (`airports` table), flight search, flight selection, booking creation (`flight_bookings`), and ticketing (`flight_transactions` + Wakanow API). Debits fare + `PaymentServiceCharges('flight')`, emails PDF/HTML `FlightBookingInvoice`, and sweeps revenue via `ProcessSafeHavenFlightRevenueSweepJob`. | `FlightController`, `FlightService`, `FlightSettlementService` (Wakanow) |
| **International eSIM** | Fetch countries & data plans, purchase/create eSIM (`esims` table), activate by ICCID, inspect profile & data usage. Admin configures `esim_markup_percentage`. | `EsimController`, `EsimService` (Sotel), `EsimWebhookController` |
| **Airtime-to-Cash** | Users fetch active `NetworkProvider` rates, calculate payout amount, and submit airtime transfer requests (`airtime_to_cash`). Admins approve/reject/delete transfers. | `Admin\NetworkProviderController` (serves both API & Admin; `AirtimeToCashController` is an empty stub) |
| **Recharge Card E-PINs** | Users pay permit fee (`EpinPermit`), fetch `EpinProvider`s and tiered `EpinRate`s, purchase E-PINs via Strowallet (`buyEpin`), and receive/download DomPDF E-PIN receipt PDFs. | `StroUsdtController` (e-PIN methods), `Admin\EpinRateController`, `PaymentChargesController::payPermit` |
| **Bulk SMS** | Save individual contacts or bulk-upload CSV into `contacts`, calculate cost (`PaymentServiceCharges('sms')`), and send SMS via Termii API. | `SmsController` |
| **AI Assistant (NLU + Vision/OCR)** | Conversational assistant (`POST /api/ai/assistant`) accepting text + optional image (receipt/bill/ID). Uses OpenAI `gpt-4o-mini` structured JSON output with local Tesseract OCR + regex fallback. Maps 8 intents (`buy_airtime`, `buy_data`, `buy_electricity`, `create_virtual_card`, `bank_transfer`, `wallet_fund`, `get_virtual_card`, `get_wallet_balance`) and executes target controllers. | `AiAssistantController`, `AI\AiNluService`, `AI\IntentRegistry` |
| **Referrals & Rewards** | Referral codes/links, stats, and history (`referrals`, `referral_rewards`). Triggered on qualifying deposits/transactions via `ReferralRewardEarned` event or `referrals:process-rewards` command. | `Referrral\ReferralController`, `ReferralService`, `Admin\ReferralManagementController`, `Admin\RewardsController` |
| **Beneficiaries, Banners, Notifications, PDF Statements** | Saved transfer/bill beneficiaries (`beneficiaries`), active promotional banners (`banners`), in-app announcements (`announcements`), FCM push + DB notifications (`notifications`), and DomPDF transaction history emailed to users (`sendTransactionHistoryPdf`). | `BeneficiaryController`, `BannerController`, `NotificationController`, `TransactionController`, `FCMService` |
| **Fraud Detection & Restricted Users** | `FraudDetectionService` runs 4 balance/ledger integrity checks on debits (`fraud_checks`), scoring 0–100 and auto-blocking/restricting/banning accounts + alerting Super Admins. Legacy restricted/banned accounts are isolated in `restricted_users`, `restricted_users_balances`, and `restricted_transaction_logs` with 1-click admin migration back to live tables. | `FraudDetectionService`, `Admin\RestrictedUserController` |
| **Admin Dashboard & Financial Ops** | Blade + Bootstrap 5 (Hyper) + Yajra DataTables admin panel (`/admin/*`): KPIs, user/KYC/tier/ban/restrict management, manual wallet credit/debit, transaction & fraud monitoring, virtual/naira/gift card/crypto/flight/eSIM/airtime-to-cash ops, revenue reports, SafeHaven revenue sweep & user disbursement reconciliation/retry + `FinancialDiscrepancy` resolution, webhook replay (`payment_webhook_events`), mass email/push/announcements/banners, fee/tier/rate/provider settings, and admin RBAC + 2FA. | `app/Http/Controllers/v1/Admin/*` (28 controllers) |

---

## 2. Codebase Architecture & Folder Map

### 2.1 Tech Stack & Key Dependencies
- **Runtime & Framework:** PHP `^8.1` (`ext-bcmath`, `ext-curl`, `ext-zip`, `ext-zlib`, `ext-http`, `ext-mbstring`), **Laravel `^10.0`**
- **Auth & RBAC:** `laravel/sanctum` `^3.2` (API tokens), `spatie/laravel-permission` `^6.20` (roles/permissions)
- **Database & Cache/Queue:** MySQL (InnoDB enforced via migration; note `README.md` mentions PostgreSQL, while `.env.example`, `config/database.php`, and migrations target MySQL including a legacy `mysql_old` connection), Redis (`predis/predis` `^3.3`), Laravel Horizon (`config/horizon.php`)
- **Admin UI & Frontend Build:** Blade templates, Bootstrap 5 (Hyper), `yajra/laravel-datatables-oracle` `^10.0`, ApexCharts, Vite `^4.0`, Axios `^1.1.2`
- **Documents, Images & OCR:** `barryvdh/laravel-dompdf` `^3.1`, `intervention/image` `^3.11` (GD), `thiagoalessio/tesseract_ocr` `^2.13`
- **Push Notifications & HTTP:** `kreait/firebase-php` `^7.19`, `laravel-notification-channels/fcm` `^3.0`, `guzzlehttp/guzzle` `^7.2`
- **Dev & Testing:** `phpunit/phpunit` `^10.0`, `mockery/mockery` `^1.4.4`, `laravel/pint` `^1.0`, `exposedev/expose` `^3.0`

### 2.2 Directory Structure & Responsibilities

```text
c:\laragon\www\Bilpay\
├── app/
│   ├── Console/
│   │   ├── Kernel.php                 # Active & disabled cron schedules
│   │   └── Commands/                  # 21 Artisan commands (reconciliation, sweeps, migrations, maintenance)
│   ├── Events/                        # 8 domain events (registration, push, disbursement, referral, migration, USDT)
│   ├── Exceptions/                    # Handler + APIException, SafeHavenException, StroUsdtException, TransferException
│   ├── Helpers/                       # Utility.php (721 lines) + 13 domain-specific daily Logger classes
│   ├── Http/
│   │   ├── Kernel.php                 # Global/group middleware & aliases (idempotency, tier, admin.auth, etc.)
│   │   ├── Controllers/v1/            # 28 Admin controllers + 54 API/Webhook controllers grouped by domain
│   │   ├── Middleware/                # Custom security, idempotency, tier, KYC, and webhook verification middleware
│   │   ├── Requests/                  # 39 FormRequest validation classes
│   │   └── Resources/                 # 16 Eloquent API Resource transformers
│   ├── Jobs/                          # 16 queue jobs (reconciliation, sweeps, card syncs, alerts, push)
│   ├── Listeners/                     # 7 event listeners
│   ├── Mail/                          # 6 Mailable classes (OTP, flight invoice, mass email, new device, referral)
│   ├── Models/                        # 60 Eloquent models
│   ├── Notifications/                 # 56 Laravel Notification classes (DB + Mail + FCM)
│   ├── Providers/                     # App, Auth, AI, Broadcast, Event, Horizon, Route, View ServiceProviders
│   ├── Services/                      # 50 business/integration services + AI/ (AiNluService, IntentRegistry, Describable)
│   └── Traits/                        # CategorizesRevenueType, HasAddressVerification, StrowalletMockedResponse
├── config/                            # Laravel configs + ai.php, horizon.php, dompdf.php, permission.php, services.php
├── database/
│   ├── factories/                     # UserFactory, UserAcrivityLogFactory (typo)
│   ├── migrations/                    # ~120 migrations (2014 through Nov 2026)
│   └── seeders/                       # 12 seeders (Admin, Role, Permission, Tier, Fees, Providers, GiftCards, Airports)
├── resources/
│   └── views/
│       ├── dashboard/                 # Admin panel Blade views (20+ feature folders, layouts, sidebar/topbar)
│       ├── email/ & emails/           # ~60 transactional email templates
│       ├── home/                      # Web password reset view
│       └── pdfs/                      # DomPDF templates (epin_receipt, transaction-history)
├── routes/
│   ├── api.php                        # REST API + webhooks (mounted at /api with throttle:api)
│   ├── admin.php                      # Admin panel routes (mounted with web middleware + optional ADMIN_DOMAIN)
│   ├── web.php                        # Health root, web password reset, /migrate, /test-sync
│   ├── channels.php & console.php     # Broadcast & console closures
├── tests/
│   ├── Feature/                       # BookFlightRequestTest, GiftCardApiTest, SafeHavenTransferControllerTest, ExampleTest
│   └── Unit/                          # ExampleTest
└── .github/workflows/main.yml         # 6-branch white-label deployment pipeline (FTP + SCP/SSH)
```

### 2.3 Design Patterns, Conventions & Shared Utilities
- **API Versioning & Response Envelope:** All controllers live under `App\Http\Controllers\v1\*`. Standard JSON responses are formatted via `Utility::outputData($status, $message, $data, $httpCode)`.
- **3-Phase Decoupled Transfer Pattern** (used in `SafeHavenTransferController`, `NombaTransferController`):
  1. Short `DB::transaction` with `Wallet::lockForUpdate()` to atomically pre-debit and create `pending` logs.
  2. External provider HTTP call **outside** the DB transaction (prevents holding row locks across network I/O).
  3. Post-call resolution (`200` → success + sweep; `4xx` → instant atomic refund; `5xx`/timeout → `processing` for webhook/cron reconciliation).
- **Transactional Inbox Pattern** (`SafeHavenWebhookController`): Persists webhooks to `payment_webhook_events` with `UNIQUE(provider, event_key)` and processes inside a single `DB::transaction` with `lockForUpdate()` and `bcmath` (scale 2).
- **Concurrency & Rate Limiting (`App\Helpers\Utility`):**
  - `Utility::executeWithWalletLock()` enforces 5 wallet ops/min (`RateLimiter`), acquires a 30s `Cache::lock("wallet_lock_{$op}_{$userId}")` with `block(2)`, and checks virtual account presence.
  - `Utility::ensureIsNotRateLimited()` enforces 2 transfers/min.
  - `SecureInAppTransferController::lockWalletsSequentially()` sorts `[sender_id, recipient_id]` before `whereIn()->lockForUpdate()` to prevent deadlocks.
- **Dedicated Daily Loggers (`app/Helpers/*Logger.php`):** 13 static wrappers mapped to daily log channels in `config/logging.php` (`payment`, `bills`, `fraud`, `redbiller`, `ai`, `kyc`, `reconcile`, `account_manager`, `virtual_cards`, `usdt`, `flight`, `esim`, `migration`).
- **Dynamic Settings Store:** Runtime configuration (preferred payment provider, SafeHaven sweep toggle/accounts, Nomba auto-provisioning, USD buy/sell markups, virtual card fees, eSIM markup, 2FA toggle, alert email, low-balance threshold) is persisted in the `settings` table (`Settings::get()` / `Utility::getSetting()`).
- **Activity Tracking:** End-user actions use `ActivityTracker` → `user_activity_logs`; admin actions use `AdminActivityLog::track()` → `admin_activity_logs`.

---

## 3. Data Layer & Models

### 3.1 Core Model & Table Map (60 Eloquent Models + 12 Unmodeled/Framework Tables)

| Domain | Models & Tables | Key Relationships & Notes |
| :--- | :--- | :--- |
| **Users, Auth, KYC & Security** | `User` (`users`, `SoftDeletes`), `Admin` (`admins`), `AdminRole` (`roles`), `UserDevice` (`user_devices`), `Kyc` (`kyc`), `Tier` (`tiers`), `FraudCheck` (`fraud_checks`), `UserActivityLog` (`user_activity_logs`), `AdminActivityLog` (`admin_activity_logs`), `AccountDeletionRequest` (`account_deletion_requests`, `SoftDeletes`) | `User` hasOne `wallet`, `kyc`, `tier` (`account_level`→`name`), `usdtWallet`, `physical_card`, `virtual_card`, `cryptoSetting`, `userDevice`, `referredBy`; hasMany `virtual_accounts` (filtered by `preferred_provider`), `allVirtualAccounts`, `transactions`, `referrals`, `virtual_cards`, `esim`, `financialDiscrepancies`. |
| **Restricted User Isolation** | `RestrictedUsers` (`restricted_users`, `SoftDeletes`), `RestrictedUsersBalance` (`restricted_users_balances`), `RestrictedTransactionLog` (`restricted_transaction_logs`) | Mirror tables isolating restricted/banned legacy accounts from live production tables. Admin can 1-click migrate back via `RestrictedUserController::migrateUser()`. |
| **Wallets, Ledger & Banking** | `Wallet` (`wallets`), `VirtualAccount` (`virtual_accounts`), `TransactionLog` (`transaction_logs`), `SafeHavenTransaction` (`safe_haven_transactions`), `NombaCustomer`, `NombaTransaction`, `PaystackCustomer`, `PaystackTransaction`, `NinePsbTransaction`, `TransferRecipient` (`transfer_recipients`), `Beneficiary` (`beneficiaries`), `MigrationRefunds` (`migration_refunds`), *(unmodeled)* `payment_webhook_events` | `TransactionLog` is the central ledger (`amount`, `charges`, `amount_before`, `amount_after`, `category`, `service_type`, `provider`, `idempotency_key`, `fee_sweep_*`, `disbursement_*`). Houses `checkLimits()` & `checkNewDeviceLimit()`. |
| **Fees, Revenue & Reconciliation** | `TransactionFee` (`transaction_fees`), `PlatformFee` (`platform_fees`), `PlatformRevenue` (`platform_revenues`), `PaymentServiceCharges` (`payment_service_charges`), `FinancialDiscrepancy` (`financial_discrepancies`) | `FinancialDiscrepancy` intentionally omits FKs on `user_id`/`transaction_log_id` and enforces `UNIQUE(transaction_log_id, discrepancy_type, sweep_reference)`. |
| **Cards (USD & Naira)** | `VirtualCard` (`virtual_cards`), `UserVirtualCard` (`user_virtual_cards`), `VirtualCardDeletionRequest` (`virtual_card_deletion_requests`), `NairaCard` (`naira_cards`), `CardTransaction` (`card_transactions`), `DeliveryFee` (`delivery_fees`) | `VirtualCard` stores cardholder KYC/customer profile; `UserVirtualCard` stores individual issued cards. |
| **Crypto & USDT** | `UsdtWallet` (`usdt_wallets`), `UsdtTransaction` (`usdt_transactions`), `CryptoProvider` (`crypto_providers`), `CryptoTransaction` (`crypto_transactions`), `UserCryptoSetting` (`user_crypto_settings`) | `UsdtTransaction` has `UNIQUE(idempotency_key)`. `UserCryptoSetting` has `UNIQUE(user_id)`. |
| **Flights, Bills, GiftCards, eSIM, E-PIN, Airtime** | `Airport`, `FlightBooking` (`UNIQUE(provider_booking_id)`), `FlightTransaction` (`UNIQUE(idempotency_key)`, `UNIQUE(reference)`), `GiftCardCategory`, `GiftCardList`, `GiftCard`, `NetworkProvider`, `AirtimeToCash` (`airtime_to_cash`), `EpinProvider`, `EpinRate`, `EpinPermit`, `Esim` | `GiftCardCategory` → hasMany `GiftCardList` → hasMany `GiftCard`. |
| **Referrals, Comms & Config** | `Referral`, `ReferralReward` (`UNIQUE(referral_id)`), `Settings` (`UNIQUE(key)`), `Banner`, `Announcement`, `BroadcastMessage` *(table mismatch!)*, `Contact` | Plus framework tables: `personal_access_tokens`, `notifications`, `jobs`, `failed_jobs`, `cache`, `cache_locks`, `sessions`, `password_resets`, `password_reset_tokens`, Spatie `permissions`/`roles`/`model_has_*`/`role_has_permissions`. |

### 3.2 Critical Schema Invariants
1. **InnoDB Enforced Everywhere:** Migration `2026_09_14_054510_convert_all_tables_to_innodb.php` converts all tables to InnoDB so row-level `LOCK FOR UPDATE` and ACID transactions work reliably.
2. **Non-Negative Wallet Balance:** `2026_10_10_212243_make_wallet_amount_unsigned.php` makes `wallets.amount` `DECIMAL(20,2) UNSIGNED DEFAULT 0.00`.
3. **One Virtual Account per User per Provider:** `UNIQUE(user_id, provider)` on `virtual_accounts`.
4. **Webhook Deduplication:** `payment_webhook_events` enforces `UNIQUE(provider, event_key)` with status lifecycle `received | processed | needs_review | failed | dead`.
5. **Composite Analytics Index:** `transaction_logs` has `idx_tx_analytics_composite` on `(created_at, status, type, provider, amount)`.
6. **Multi-User Devices:** `user_devices` enforces `UNIQUE(user_id, device_id)` (dropped global `device_id` uniqueness).

### 3.3 Caching, Queues, Events & Scheduled Tasks
- **Caching:** Redis (`predis`) or file/database (`CACHE_DRIVER`). Used for OAuth tokens (`safe_haven_access_token`, `nomba_access_token`, `nine_psb_access_token`, `wakanow_access_token`), FX rates (60s), SafeHaven account snapshots (45s), ZiiroPay low-balance alert cooldown (4h), push dedupe (10s), idempotency responses (24h), and distributed wallet locks (`Cache::lock`).
- **Event → Listener Map (`EventServiceProvider`):**
  - `AccountRegistered` → `AccountRegisteredListener` (Sync: Paystack customer creation)
  - `PushNotificationEvent` → `HandlePushNotification` (Sync → `SendPushNotificationJob`)
  - `UserNgnDisbursementRequested` → `ProcessSafeHavenDisbursement` (**Queued**, `$afterCommit = true`, `$tries = 1`)
  - `ReferralRewardEarned` → `HandleReferralReward` (Sync: credits referral `TransactionLog`)
  - `InitialBalanceTransferTriggered` → `ProcessInitialTransfer` (**Runs Sync** — missing `implements ShouldQueue`!)
  - `UserVerifiedForNomba` → `CreateNombaVirtualAccount` (Sync: creates Nomba customer & VA)
  - `UsdtSoldEvent` → `ProcessUsdtSalePayout` (**Runs Sync** — missing `implements ShouldQueue`!)
- **Active Scheduled Tasks (`app/Console/Kernel.php`):**
  1. `ProcessPendingBillTransaction` job — `everyMinute()` (reconciles pending VTpass bills)
  2. `devices:lift-restrictions` — `hourly()` (lifts 24h new-device limits)
  3. `logs:archive` — `daily()` (moves dated logs into `storage/logs/records/`)
  4. `strowallet:sync-pending-kyc` — `0 0,5,10,15,20 * * *` (5x/day, polls pending Strowallet KYC)
  - *Note:* `ProcessPendingBettingTransaction`, `ProcessPendingCardWithdrawals`, `DispatchCardSyncs`, `referrals:process-rewards`, `ai:cleanup-images`, `revenue:retry-failed-usd-sweeps`, and `horizon` are **commented out**; `sweeps:reconcile-revenue` is not scheduled in `Kernel.php`.
- **Key Operational Artisan Commands:** `sweeps:reconcile-revenue`, `revenue:retry-failed-usd-sweeps`, `safehaven:sync`, `strowallet:sync-pending-kyc`, `referrals:process-rewards`, `app:refresh-usdt-wallets`, `usdt:regenerate-all`, `app:migrate-old-*` (6 legacy DB migration commands), `app:import-airports`, `make:service`.

---

## 4. Entry Points, Routes & APIs

### 4.1 Route Entry Points (`RouteServiceProvider`)
- **`routes/api.php`** → Mounted at `/api` with `api` middleware (`throttle:api` = 60 req/min per user or IP).
- **`routes/admin.php`** → Mounted with `web` middleware in `local`/`staging`/`production`, AND also mounted on `$adminDomain` (`admin.test` locally or `ADMIN_DOMAIN` env) **without `web` middleware**.
- **`routes/web.php`** → Mounted with `web` middleware (health check `/`, password reset `/password/change`, plus unauthenticated `/migrate` and `/test-sync`).

### 4.2 Major API Route Groups (`/api/*`)
- **Auth & Profile:** `/user`, `/user/search`, `/auth/*` (`register`, `login`, `login-pin`, `verify-email`, `resend-email-otp`, `forget-password`, `reset-password-guest`, `change-password`, `change-pin`, `reset-pin`, `save-token`, `logout`), `/account/deletion/*`, `/update-profile-image`.
- **Payments & Transfers:** `/payment/in-app-transfer`, `/payment/calculate-charges`, `/payment/get-service-charge`, `/payment/pay/epin/permit`, `/payment/preferred-payment`, `/payment/paystack-*`, `/payment/nomba-*`, `/payment/transfer/safehaven/*` (active), `/payment/transfer/nomba/*`, `/payment/transfer/9psb/*`, `/payment/transfer/bank*` (Paystack).
- **Bills & Utilities:** `/bill/*` (airtime, data, cable, electricity, JAMB, WAEC, Spectranet, Smile, international airtime, Reloadly gift cards).
- **Betting:** `/betting/betsites`, `/betting/verify-account`, `/betting/redbiller-fund`, `/betting/verify-transaction/{reference}`.
- **Cards, USDT & E-PINs:** `/strollwallet/*` (`tier:tier_2`, `strowallet.kyc.check` — USD virtual cards, fees, USDT wallet/send/convert/fund, E-PINs), `/eversend/card/*` (`tier:tier_3`), `/cards/*` (`tier:tier_3` — Naira cards).
- **Crypto & Gift Cards:** `/crypto/*` (providers, sell, dashboard, transactions, payout account settings), `/giftcards/*` (categories, subcategories, my-list, sell).
- **Travel & Telecom:** `/wakanow/flight/*` (search, select, book, ticket, bookings, airports), `/esim/*`, `/airtime-to-cash/*`, `/bulk-sms/*`.
- **KYC, Referrals, Notifications, AI, Misc:** `/kyc/*` (Dojah BVN/NIN/DL, tiers, SafeHaven OTP/sub-account), `/transaction/*`, `/beneficiary/*`, `/referral/*`, `/notification/*`, `/banner/all`, `/ai/assistant`, `/e-pin/rate`, `/transaction/charges`.
- **Webhooks:** `/webhook/safehaven/{token?}`, `/webhook/nomba`, `/webhook/paystack`, `/webhook/9psb`, `/webhook/verify-vtu-bills` (VTpass), `/webhook/redbiller`, `/webhook/kyc` (Dojah), `/webhook/virtual-card` (Strowallet), `/webhook/esim` (Sotel), `/webhooks/card/*` (Naira cards).

### 4.3 Authentication, Authorization & Middleware Flow
- **End Users:** `auth:sanctum` (Bearer tokens, `web` guard). Rate limiters: `api` (60/min), `login` (5/min by `email_or_username|ip`), `throttle:5,1` on most debit/vending routes.
- **Custom Middleware (`app/Http/Kernel.php`):**
  - `idempotency` (`EnsureIdempotency`): Reads `idempotency_key` header, locks for 10s, caches successful JSON responses for 24h, sets `$request->attributes->set('idempotency_key', $key)`.
  - `tier` (`RestrictAccountTier`): Enforces `tier_1` / `tier_2` / `tier_3`.
  - `strowallet.kyc.check` (`EnsureStrowalletKycNotPending`): Blocks `/strollwallet/*` while Strowallet KYC is `pending`.
  - `verify.strowallet` (`VerifyStrowalletWebhook`): HMAC-SHA256 check on `X-Strowallet-Signature` (has bypass bug — see §6).
  - `admin.auth` (`AdminAuthentication`): Checks `Auth::guard('admin')`.
- **Admin Panel Auth & RBAC:**
  - Separate `admin` session guard (`App\Models\Admin`). Optional global 6-digit email 2FA controlled by `Settings::get('confirm_2_factor', 0)`.
  - Uses Spatie `roles`/`permissions` seeders (`user`, `admin`, `super-admin`, `developer`; 20 seeded permissions), **but `Admin` overrides `hasRole()`/`hasAnyPermission()` to read `admins.role` and `admins.permissions` JSON columns**, and **enforcement is UI-only** (sidebar visibility; no backend permission middleware on routes/controllers).

---

## 5. External Integrations & Config

### 5.1 Third-Party Services & Webhooks

| Provider | Role | Primary Services | Webhook / Callback |
| :--- | :--- | :--- | :--- |
| **SafeHaven MFB** | Primary NGN banking rail: OAuth2 RS256 JWT sub-accounts, KYC OTP, bank transfers, bill vending, fee absorption, outbound subsidization, revenue sweeps, disbursements, VTpass reversals | `SafeHavenApiService`, `SafeHavenSettlementService`, `SafeHavenRevenueSweepService`, `SafeHavenDisbursementService`, `SafeHavenFeeAbsorptionService`, `SafeHavenOutboundSubsidizationService`, `SafeHavenVtPassReversalService`, `SafeHavenBillService`, `SafeHavenKYCVerificationService` | `POST /api/webhook/safehaven/{token?}` (secret + optional IP allowlist; Transactional Inbox) |
| **Paystack** | Alt/legacy NGN DVAs, card checkout, bank transfers | `PaystackService`, `PaystackTransferService` | `POST /api/webhook/paystack` (HMAC-SHA512), `GET /api/payment/paystack-callback` |
| **Nomba** | Alt/legacy NGN VAs, checkout, bank & wallet transfers, migration balance payouts | `NombaService`, `NombaWalletTransferService` | `POST /api/webhook/nomba` (HMAC + timestamp), `GET /api/payment/nomba-callback` |
| **9PSB** | Legacy WaaS VAs, KYC tier upgrades, bank transfers, VAS bills | `NinePaymentService`, `NinePSBBILLService`, `NinePSBKYCVerificationService` | `POST /api/webhook/9psb` |
| **ZiiroPay (BitVCard)** | Active USD virtual cards + master USD float balance monitoring | `StrollWalletService`, `StrollWalletSettlementService`, `ZiiroPayWalletService` | `POST /api/webhook/virtual-card` (`verify.strowallet`) |
| **Strowallet** | TRC20 USDT wallets/transfers, e-PINs, FX rates, Naira physical/virtual cards | `StroUsdtService`, `CardService`, `CardWebhookService`, `InitializeStrollwallet` | `POST /api/webhook/virtual-card`, `POST /api/webhooks/card/*` |
| **Eversend** | Legacy USD virtual cards | `EversendCardService` | None |
| **VTpass** | Primary utility & bill vending aggregator | `VtPassService`, `VTpassWebhookService`, `VendingService` | `POST /api/webhook/verify-vtu-bills` |
| **NCWallet** | Default betting funding & verification | `BettingService`, `BettingVendingService`, `BettingSettlementService` | `GET/POST /api/betting/verify-transaction/{ref}` |
| **Redbiller** | Alt betting funding & verification | `BettingVendingService`, `BettingController` | `POST /api/webhook/redbiller` (stub) |
| **Reloadly** | International gift cards (currently hardcoded to sandbox URL) | `ReloadlyService` | None |
| **Dojah** | BVN/NIN/DL KYC verification & webhook-driven tier upgrades | `DojahService` | `POST /api/webhook/kyc` |
| **Wakanow** | Flight search, booking & ticketing | `FlightService`, `FlightSettlementService` | None |
| **Sotel** | International eSIM data plans & provisioning | `EsimService` | `POST /api/webhook/esim` (stub) |
| **OpenAI + Tesseract OCR** | AI Assistant NLU (`gpt-4o-mini` + vision) with local OCR/regex fallback | `AI\AiNluService`, `AI\IntentRegistry` | None |
| **Firebase (FCM)** | Mobile & web push notifications (`config/firebase.json`) | `FCMService` | None |
| **Termii / SendTruly** | Bulk SMS | `SmsController` | None |

### 5.2 SafeHaven Dual Operating Mode (`Settings::get('should_sweep')`) & Transfer State Machine
- **`should_sweep`** is stored strictly as `0` or `1` in `settings`.
- **`should_sweep = 1` (Auto-Sweep):** SafeHaven sweeps deposits from user sub-accounts straight into `SAFEHAVEN_DEFAULT_ACCOUNT` / `safehaven_sweep_account`. Outbound transfers debit `default_account`, and manual revenue sweeps, fee absorption, and outbound subsidization are bypassed.
- **`should_sweep = 0` (Isolated Sub-Accounts):** User funds remain in their individual SafeHaven sub-accounts. Bilpay programmatically:
  - Sweeps vending/fee revenue from user sub-account → `safehaven_revenue_account` (`SafeHavenSettlementService`).
  - Absorbs inward deposit fees (`₦5` / `0.5%` / `₦50`) from `safehaven_fee_absorption_account` → user sub-account (`SafeHavenFeeAbsorptionService`).
  - Subsidizes outbound transfer provider fees and deducts stamp duty/VAT on outbound webhooks (`SafeHavenOutboundSubsidizationService`).
  - Disburses refunds/payouts from revenue account → user sub-account (`SafeHavenDisbursementService`).
- **Intentional Outbound Transfer State Machine:** `pending` (local pre-debit) → `success` (synchronous `/transfers` API confirmed, webhook not yet processed) → `successful` (finalized by outbound webhook; triggers post-commit subsidization + notifications once and guards against duplicate webhooks). `SafeHavenWebhookController` intentionally overwrites `provider_response` with the webhook payload because the provider webhook is the authoritative final record.

### 5.3 Required Environment Variables (Keys Only — No Secrets)
- **App/Domains:** `APP_NAME`, `APP_ENV`, `APP_KEY`, `APP_DEBUG`, `APP_URL`, `ASSET_URL`, `ADMIN_DOMAIN`, `API_DOMAIN`, `BCRYPT_ROUNDS`
- **Databases (Primary + Legacy `mysql_old`):** `DB_CONNECTION`, `DATABASE_URL`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_SOCKET`, `DB_OLD_HOST`, `DB_OLD_PORT`, `DB_OLD_DATABASE`, `DB_OLD_USERNAME`, `DB_OLD_PASSWORD`, `DB_OLD_SOCKET`
- **Redis / Cache / Queue / Horizon / Session / Sanctum:** `REDIS_CLIENT`, `REDIS_HOST`, `REDIS_USERNAME`, `REDIS_PASSWORD`, `REDIS_PORT`, `REDIS_DB`, `REDIS_CACHE_DB`, `REDIS_QUEUE`, `CACHE_DRIVER`, `QUEUE_CONNECTION`, `HORIZON_NAME`, `HORIZON_DOMAIN`, `HORIZON_PATH`, `SESSION_DRIVER`, `SESSION_LIFETIME`, `SESSION_DOMAIN`, `SESSION_SECURE_COOKIE`, `SANCTUM_STATEFUL_DOMAINS`
- **Mail / Storage / Broadcast:** `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`, `FILESYSTEM_DISK`, `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, `AWS_BUCKET`, `BROADCAST_DRIVER`, `PUSHER_APP_ID`, `PUSHER_APP_KEY`, `PUSHER_APP_SECRET`, `PUSHER_APP_CLUSTER`
- **SafeHaven:** `SAFEHAVEN_BASE_URL`, `SAFEHAVEN_CLIENT_ID`, `SAFEHAVEN_PRIVATE_KEY`, `SAFEHAVEN_DEFAULT_ACCOUNT`, `SAFEHAVEN_CALLBACK_URL`, `SAFEHAVEN_WEBHOOK_SECRET`, `SAFEHAVEN_SWEEP_REVENUE` (+ RSA key file `storage/keys/privatekey.pem`)
- **Paystack:** `PAYSTACK_BASE_URL`, `PAYSTACK_PK`, `PAYSTACK_SK`, `PAYSTACK_CALLBACK`, `PAYSTACK_WEBHOOK_SECRET` *(note: `config/services.php` uses `getenv()` for Paystack)*
- **Nomba:** `NOMBA_BASE_URL`, `NOMBA_CLIENT_ID`, `NOMBA_CLIENT_SECRET`, `NOMBA_ACCOUNT_ID`, `NOMBA_WEBHOOK_SECRET`
- **9PSB:** `NINE_PSB_BASE_URL`, `NINE_PSB_USERNAME`, `NINE_PSB_PASSWORD`, `NINE_PSB_CLIENT_ID`, `NINE_PSB_CLIENT_SECRET`, `NINE_PSB_DEFAULT_ACCOUNT`, `NINE_PSB_USERNAME_BILL`, `NINE_PSB_PASSWORD_BILL`
- **Strowallet / ZiiroPay / Eversend:** `STROLLWALLET_BASE_URL`, `STROLLWALLET_PRIVATE_KEY`, `STROLLWALLET_PUBLIC_KEY`, `STROWALLET_MODE`, `STROWALLET_WEBHOOK_URL`, `STROWALLET_WEBHOOK_SECRET`, `ZIROPAY_BASE_URL`, `ZIROPAY_PRIVATE_KEY`, `ZIROPAY_PUBLIC_KEY`, `ZIROPAY_VIP_KEY`, `ZIROPAY_WEBHOOK_URL`, `EVERSEND_BASE_URL`, `EVERSEND_API_KEY`, `EVERSEND_CLIENT_ID`, `EVERSEND_CLIENT_SECRET`, `EVERSEND_SECRET`
- **Bills / Betting / GiftCards / KYC / Travel / eSIM / AI / Push / SMS:** `VTPASS_BASE_URL`, `VTPASS_USERNAME`, `VTPASS_PASSWORD`, `REDBILLER_BASEURL`, `REDBILLER_PUBLIC_KEY`, `REDBILLER_PRIVATE_KEY`, `REDBILLER_CALLBACK_URL`, `REDBILLER_AUTHENTICATION_HOOK`, `NC_BASE_URL`, `NC_SECRET_KEY`, `NC_PIN`, `NC_WALLET_PUBLIC_KEY`, `NC_WALLET_SECRET_KEY`, `NC_WALLET_PIN`, `RELOADLY_CLIENT_ID`, `RELOADLY_CLIENT_SECRET`, `DOJAH_BASE_URL`, `DOJAH_APP_ID`, `DOJAH_SEC_KEY`, `DOJAH_PUB_KEY`, `WAKANOW_BASE_URL`, `WAKANOW_USERNAME`, `WAKANOW_PASSWORD`, `SOTEL_BASE_URL`, `SOTEL_LIVE_API_KEY`, `SOTEL_TIMEOUT`, `AI_PROVIDER`, `OPENAI_MODEL`, `OPENAI_API_KEY`, `OPENAI_BASE`, `FCM_SERVER_KEY` (+ `config/firebase.json`), `TERMII_API_KEY`, `TERMII_SENDER_ID`, `SENDTRULY_API_KEY`

---

## 6. Critical Business Rules & Gotchas

### 6.1 High-Severity Security & Auth Vulnerabilities (Be Very Careful Here!)
1. **Unauthenticated Admin & Utility Endpoints:**
   - `routes/admin.php:386-409`: 20 admin AJAX/settings routes are **outside `admin.auth`**, including `POST /users/bulk-delete`, `POST /settings/alert-email`, `POST /settings/treshold`, and all DataTables PII/transaction/wallet/fraud feeds.
   - `routes/admin.php:51`: `POST /admin/settings/2fa` is outside `admin.auth` (anyone can toggle global admin 2FA).
   - `routes/web.php`: `GET /migrate` (runs `migrate --force` + clears caches) and `GET /test-sync` are completely public.
   - `routes/api.php`: Public routes include `POST /api/migration` (replays initial balance payouts for arbitrary `user_id`!), `GET /api/all` (dumps all users), `GET /api/test` (overwrites every user's referral code!), `GET /api/test-artisan` (runs `referrals:process-rewards`), `GET /api/test-auth`, `POST /api/payment/update/{id}`, `POST /api/document/upload`, `POST /api/payment/pay/epin/permit`.
2. **Webhook Verification Bypasses & Missing Checks:**
   - `VerifyStrowalletWebhook` (`app/Http/Middleware/VerifyStrowalletWebhook.php:15-17`): If `X-Strowallet-Signature` header is omitted, it **allows the request through**!
   - `NINEPSBWebhookController` (`/webhook/9psb`), `DojahWebhookController` (`/webhook/kyc`), `CardWebhookController` (`/webhooks/card/*`), `VTpassWebhookController` (`/webhook/verify-vtu-bills`) have **zero signature/auth verification** — allowing forged deposits, KYC tier upgrades, and card debits/refunds.
3. **Unlimited Betting Refund Bug:** `GET/POST /api/betting/verify-transaction/{reference}` (`BettingVerificationController`) is unauthenticated and refunds failed transactions without checking if `status === 'failed'` already.
4. **Zero Backend Admin RBAC Enforcement & Split-Brain:** `Admin` reads `admins.role` & `admins.permissions` JSON instead of Spatie tables, and **no route/controller enforces permissions** (sidebar-only hiding). `AdminController::index()` calls Spatie's `hasPermissionTo('view revenues')` which always fails for non-super-admins. `HorizonServiceProvider` unconditionally returns `true` for Horizon auth.
5. **AI Assistant Bypasses All Route Middleware:** `AiAssistantController` instantiates target controllers directly (`$controller->$method($request)`), bypassing `idempotency`, `throttle`, `tier`, and `strowallet.kyc.check`.
6. **Hardcoded Secrets / PII in VCS:** Root files `kyc.php`, `test.php`, `test-former.php` contain a hardcoded ZiiroPay public key and real personal PII. `StrowalletMockedResponse` contains real developer data. `SafeHavenKYCVerificationService:378` has a hardcoded phone number.

### 6.2 Financial, Concurrency & Idempotency Gotchas
- **Idempotency Middleware Scope:** `EnsureIdempotency` caches globally under `idempotency:{$key}` (not scoped to `user_id` or route), reads header `idempotency_key` (underscore) while error text says `Idempotency-Key` (hyphen), and runs on `['POST', 'GET']`.
- **Missing `implements ShouldQueue` (Silent Synchronous Execution):**
  - **4 Jobs** (`Notify`, `SendPushNotificationJob`, `ProcessSafeHavenNgnRevenueSweepJob`, `ProcessStrowalletUsdRevenueSweepJob`) and **2 Listeners** (`ProcessInitialTransfer`, `ProcessUsdtSalePayout`) import `ShouldQueue` and define `$tries`/`$backoff` but **omit `implements ShouldQueue`**, causing them to block HTTP requests synchronously.
- **Event Double-Discovery Risk:** `EventServiceProvider::shouldDiscoverEvents()` returns `true` while `$listen` also manually maps all custom events. Verify listener execution counts when touching events.
- **Missing PIN / Limit / Lock Checks on Selected Debits:**
  - `SafeHavenTransferController`: `isDuplicateTransfer` is commented out and `performFraudChecks` is never called.
  - `SecureInAppTransferController`: does not call `TransactionLog::checkLimits()`.
  - `StroUsdtController::buy` (E-PINs): calls Strowallet `buyEpin` **before** debiting the wallet (race condition), has no lock or PIN check, trusts client `charges`.
  - `FlightController::ticketFlight`: no PIN check, trusts client `Amount`, and `catch` block calls both `DB::rollBack()` and `revertWalletDebit()` (double-refund risk).
  - `SmsController::sendSMS`: trusts client `cost`, no lock/transaction/idempotency, logs `transaction_pin` in plaintext.
  - `NinePsbTransferController`: locks funds before checking if user has a 9PSB account (can permanently lock funds).
- **Disabled / Broken Financial Flows:**
  - `UsdtConversionService::convertCurrency()` is hardcoded to return "temporarily unavailable" (real code is in `convertCurrency001()`).
  - `BettingSettlementService::dispatchBettingToSafeHaven()` sets `fee_sweep_status = 'processing'` before calling `SafeHavenRevenueSweepService`, causing `SafeHavenSettlementService::settle()` to skip it.
  - `StrollWalletWebhookController::handleCardTopupSuccess()` updates `status = 'successful'` before checking `if ($transaction->status === 'successful') return;`, so top-up notifications never fire.
  - `FraudDetectionService` sets `is_ban = 0` (instead of `1`) in the `ban_account` branch (`score >= 80`).
  - `ReloadlyService` hardcodes the sandbox URL in production.
  - `SafeHavenBillService::buyElectricity()` and `buyCable()` both POST to `/vas/pay/airtime`.

### 6.3 Schema, Routing, Naming & Deployment Quirks
- **Table / Relationship Mismatches:**
  - `BroadcastMessage` model defaults to `broadcast_messages`, but the migration creates `broadcasted_messages`.
  - `VirtualCardDeletionRequest::virtual_cards()` joins `id` = `id` instead of `virtual_card_id`.
  - `VirtualCard`, `NairaCard`, and `Banner` cast `deleted_at` without using `SoftDeletes`.
- **Route Shadowing & Collisions:**
  - `routes/api.php:277` `GET /strollwallet/{type}` shadows `GET /strollwallet/usdt-history` (L285).
  - `routes/admin.php`: duplicate route name `transactions.data` (L164 & L406), duplicate `virtual-card/deletion/requests` (L280-281), double `/admin/admin/...` prefixes, and `GET /admin/dashboard/broadcast-message` pointing to non-existent `Illuminate\Broadcasting\BroadcastController::broadcastMessage`.
  - `routes/web.php`: duplicate route name `password.change`.
- **Case-Sensitivity & Spelling Traps (Linux Production!):**
  - `VirtualCardFeeController::__construct(StrollwalletService $service)` uses lowercase `w` vs `StrollWalletService` (fatal on Linux).
  - Intentional-in-codebase typos to match when referencing: `Referrral` (namespace), `BeneficaryService`, `UserAcrivityLogFactory`, `BettingPaymenSucessful`, `PaystackTransferSucessfull`, `TierTwoUpgradeNotifcation`, `TierThreeUpgradeNotifcation`, `VirtualCardAccoutCreatedSucessfully`, `buy_broadband_spectranent`, `NinePSBcController`, `kyc/configuaration`.
- **CI/CD & Performance:**
  - `.github/workflows/main.yml:70` has a typo `$GIT  HUB_ENV` breaking `kobo` branch deployments.
  - `ViewServiceProvider` runs `AccountDeletionRequest::pending()->count()` on **every Blade view** (`View::composer('*', ...)`) for authenticated admins.
  - `SafeHavenWebhookController` expects `token` as a query param (`?token=...`) even though the route defines `/webhook/safehaven/{token?}`.
