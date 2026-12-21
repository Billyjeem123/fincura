<?php

namespace App\Services;

class SweepConstants
{
    public const SERVICES = [
        'airtime',
        'data',
        'electricity',
        'cable',
        'tv',
        'virtual_card_funding',
        'virtual_card_withdrawal',
        'betting_fund',
        'flight_payment',
        'conversion',
        'external_bank_transfer',
    ];

    public const chargeOnlyCategories = [
        'external_bank_transfer',
        'virtual_card_withdrawal',
    ];

    /**
     * Centralized SafeHaven settlement status contract.
     *
     * Every outstanding obligation (including historical `failed_ngn_sweep` rows) MUST remain
     * visible in liquidity & reconciliation calculations until definitively completed or skipped.
     */
    public const OUTSTANDING_SWEEP_STATUSES = [
        'pending',
        'processing',
        'failed',
        'failed_ngn_sweep',
        'needs_review',
    ];

    /**
     * Statuses that MAY be eligible for automated retry ONLY AFTER verifying that no provider
     * transfer was started (or that failure_classification is a proven no-debit failure).
     */
    public const RETRYABLE_FAILED_SWEEP_STATUSES = [
        'failed',
        'failed_ngn_sweep',
    ];

    /**
     * Statuses where a provider transfer may have been initiated and SafeHaven status MUST be
     * verified via reconcile() before any retry is ever considered.
     */
    public const AMBIGUOUS_SWEEP_STATUSES = [
        'processing',
        'needs_review',
    ];

    /**
     * Definitively resolved or non-sweepable statuses.
     */
    public const TERMINAL_SWEEP_STATUSES = [
        'completed',
        'completed_ngn',
        'completed_usdt',
        'already_completed',
        'skipped_auto_sweep',
        'skipped_no_fee',
        'skipped_zero_amount',
        'skipped_provider',
        'skipped_refunded',
    ];

    /**
     * Unresolved debit TransactionLog statuses whose funds are committed in flight.
     * These are NEVER eligible for automated revenue settlement, but MUST be reserved in
     * liquidity & reconciliation math and MUST block unsafe Force Sync operations.
     */
    public const UNRESOLVED_DEBIT_TX_STATUSES = [
        'pending',
        'processing',
        'needs_reconciliation',
    ];
}
