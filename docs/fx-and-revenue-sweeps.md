# FX Pricing Correction & Revenue Sweeps Developer Documentation

## 1. Files & Functions Changed
- `app/Helpers/Utility.php` — `getAppBuyRate()`, `getAppSellRate()`, `formatFullPrecisionRate()`
- `app/Services/UsdtConversionService.php` — `getExchangeRate()`, `getFxQuote()`, `convertCurrency()`
- `app/Http/Controllers/v1/VirtualCard/StroUsdtController.php` — `getExchangeRate()`, `convert()`
- `tests/Unit/FxPricingTest.php` — Exact regression tests for BUY (`1468.00`) and SELL (`1352.80`)

## 2. Previous Calculation (Bug)
- `Utility::getAppBuyRate()` and `Utility::getAppSellRate()` defaulted missing markup settings to `'0'` and truncated the resulting rate with `bcadd(..., 0)` / `bcsub(..., 0)`:
  - BUY `1468.00 * 1.015 = 1490.02` was truncated to **`1490.00`**.
  - SELL `1352.80 * 0.988 = 1336.5664` was truncated to **`1336.00`** (underpaying `$100` by `₦56.64`).
- `StroUsdtController::getExchangeRate()` reformatted `rate` via `(float)` instead of passing the authoritative `customer_rate` string directly.

## 3. Corrected Calculation
Both quote display (`GET /api/strollwallet/usdt/exchange-rate`) and conversion execution (`POST /api/strollwallet/usdt/convert`) route through `UsdtConversionService::getExchangeRate()` and `UsdtConversionService::getFxQuote()` using `bcmath` at 8-decimal precision without premature rate truncation:

- **NGN → USDT (BUY, default `+1.50%`)**:
  - `customer_buy_rate = provider_rate + (provider_rate * buy_markup / 100)` (full precision)
  - `usd_received = bcdiv(ngn_amount, customer_buy_rate, 8)`
- **USDT → NGN (SELL, default `−1.20%`)**:
  - `customer_sell_rate = provider_rate - (provider_rate * sell_markup / 100)` (full precision)
  - `ngn_received = bcadd(bcmul(usd_amount, customer_sell_rate, 8), '0', 2)`

## 4. Verified Spec Examples
| Scenario | Provider Rate | Markup | Customer Rate | Input | Customer Output | Provider Equivalent | BillVault Revenue |
| --- | --- | --- | --- | --- | --- | --- | --- |
| **Test A (BUY)** `NGN → USDT` | `1468.00` | `+1.50%` | `1490.02` | `₦100,000.00` | `67.11319311 USDT` | `₦98,522.17` | `₦1,477.83` |
| **Test B (SELL)** `USDT → NGN` | `1352.80` | `−1.20%` | `1336.5664` | `$100.00 USDT` | `₦133,656.64` | `₦135,280.00` | `₦1,623.36` |

## 5. How Revenue Is Calculated & Persisted
- **BUY (`NGN_TO_USDT`)**: `provider_equivalent = usd_received * provider_rate`; `billvault_revenue = ngn_amount - provider_equivalent`.
- **SELL (`USDT_TO_NGN`)**: `provider_equivalent = usd_amount * provider_rate`; `billvault_revenue = provider_equivalent - ngn_received`.
- Every conversion persists `provider`, `conversion_id`, `quote_id`, `idempotency_key`, `direction`, `source_currency`, `destination_currency`, `provider_rate`, `customer_rate`, `markup_percent`, `source_amount`, `customer_amount`, `provider_equivalent`, `billvault_revenue`, and wallet before/after balances in `transaction_logs.fee_sweep_meta` (with `charges` set to the exact 2-decimal NGN revenue).

## 6. Revenue Sweeps & Disbursements Across All Verticals (Isolated SafeHaven Mode, `should_sweep = 0`)
- **NGN → USDT Conversion**: Debits `totalNgnDebited` from user's local wallet, records `amount = principalNgn`, `charges = feeNgn`, and post-commit calls `SafeHavenSettlementService::settle()` (`FXSWEEP{txId}-{attempt}`) to move `principalNgn + feeNgn` from the user's SafeHaven VA → `safehaven_revenue_account`.
- **USDT → NGN Conversion**: Credits `convertedNgn` to user's local wallet and post-commit dispatches `UserNgnDisbursementRequested` → `ProcessSafeHavenDisbursement` → `SafeHavenDisbursementService::disburse()` (`SHDISB-{txId}-{attempt}`) from `safehaven_revenue_account` → user's SafeHaven VA (with `SafeHavenWebhookController` ignoring `SHDISB-` and platform-origin credits so the user is never double-credited).
- **Virtual Card Creation & Funding (NGN)**: Verifies SafeHaven VA liquidity (with 3-minute snapshot cache), debits exact 2-decimal `principal + charges`, stores `amount = principal` and `charges = fee`, and sweeps `principal + charges` (`SWP...`) from user's SafeHaven VA → `safehaven_revenue_account`.
- **Virtual Card Creation & Funding (USD/USDT)**: Debits `usdt_wallets.balance` by `principal + fee`; Strowallet consumes `principal` for the card, and `ProcessStrowalletUsdRevenueSweepJob` converts & sweeps **`charges` only** (`EXCH-{txId}` → `SWP-{txId}`) from Strowallet USD → SafeHaven NGN revenue account.
- **VTpass Bills / Flights / Betting**: Post-commit sweeps `amount + charges` via `SafeHavenSettlementService::settle()` (`VTSWEEP`, `FLSWEEP`, `BET_REV_`), strictly gated on `!should_sweep && preferred_provider === 'safehaven'`.
- **Reconciliation**: `sweeps:reconcile-revenue` runs every 15 minutes; `safehaven:reconcile-wallets` runs nightly at `02:00` (ignoring decimal-only gaps `< ₦1.00`); admins can trigger `Reconcile Wallet` or audited `Force Sync` from `/admin/revenue-sweeps`.

## 7. Display & Execution Alignment Confirmation
Both `GET /api/strollwallet/usdt/exchange-rate` and `POST /api/strollwallet/usdt/convert` call `UsdtConversionService::getExchangeRate()` → `Utility::getAppBuyRate()` / `Utility::getAppSellRate()`, guaranteeing `Displayed Rate === Confirmation Rate === Executed Customer Rate`.
