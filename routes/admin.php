<?php

use App\Http\Controllers\v1\Admin\AccountDeletionAdminController;
use App\Http\Controllers\v1\Admin\AdminAuthController;
use App\Http\Controllers\v1\Admin\AdminController;
use App\Http\Controllers\v1\Admin\AdminWalletTransactionController;
use App\Http\Controllers\v1\Admin\CryptoController;
use App\Http\Controllers\v1\Admin\EmailController;
use App\Http\Controllers\v1\Admin\EpinRateController;
use App\Http\Controllers\v1\Admin\EsimSettingsController;
use App\Http\Controllers\v1\Admin\FlightManagementController;
use App\Http\Controllers\v1\Admin\FxConversionManagementController;
use App\Http\Controllers\v1\Admin\KycManagementController;
use App\Http\Controllers\v1\Admin\MigrationRefundsController;
use App\Http\Controllers\v1\Admin\NairaCardController;
use App\Http\Controllers\v1\Admin\NetworkProviderController;
use App\Http\Controllers\v1\Admin\PaymentWebhookAdminController;
use App\Http\Controllers\v1\Admin\PlatformRevenueController;
use App\Http\Controllers\v1\Admin\ProfileController;
use App\Http\Controllers\v1\Admin\PushNotificationController;
use App\Http\Controllers\v1\Admin\ReferralManagementController;
use App\Http\Controllers\v1\Admin\RestrictedUserController;
use App\Http\Controllers\v1\Admin\RevenueSweepController;
use App\Http\Controllers\v1\Admin\RewardsController;
use App\Http\Controllers\v1\Admin\TransactionAnalyticsController;
use App\Http\Controllers\v1\Admin\UserDisbursementController;
use App\Http\Controllers\v1\Admin\VirtualCardSettingsController;
use App\Http\Controllers\v1\Admin\TransactionFeeController;
use App\Http\Controllers\v1\Banner\BannerController;
use App\Http\Controllers\v1\VirtualCard\GiftCardController;
use App\Http\Controllers\v1\Admin\GiftCardCategoryController;
use Illuminate\Broadcasting\BroadcastController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Admin Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!!
|
*/


Route::view('/admin/login', 'login')->name('admin.login');
Route::view('/admin/otp/login', 'otp')->name('admin.otp');
Route::post('/admin/login', [\App\Http\Controllers\v1\Admin\AdminAuthController::class, 'loginAdmin'])->name('login.submit')->middleware('throttle:5,1');
Route::post('/admin/verify-2fa', [AdminAuthController::class, 'verify2FA'])->middleware('throttle:5,1');
Route::post('/admin/settings/2fa', [AdminAuthController::class, 'update2FA'])->name('admin.settings.2fa')->middleware('admin.auth');


Route::middleware('admin.auth')->prefix('admin')->group(function () {

    /**
     * Dashboard & Home
     */
    Route::get('/', [AdminController::class, 'index'])->name('admin.home');
    Route::get('/admin/wakanow-balance', [AdminController::class, 'checkWakanowBalance'])->name('admin.wakanow.balance');
    Route::get('/logout', [AdminController::class, 'logout'])->name('admin.logout');


    // Payment Webhooks (Nomba, etc.)
    Route::get('/payment', [PaymentWebhookAdminController::class, 'index'])->name('payment.index');
    Route::get('/payment/data', [PaymentWebhookAdminController::class, 'eventsData'])->name('payment.data');
    Route::post('/payment/replay/{id}', [PaymentWebhookAdminController::class, 'replay'])->name('payment.replay')->middleware('admin.permission:manage settings');

    /**
     * User Management
     */
    Route::get('/user-management', [AdminController::class, 'userManagement'])->name('admin.management');

    Route::get('/user-management/{id}', [AdminController::class, 'UserFullInformation'])->name('user.info');
    Route::get('/active-users', [AdminController::class, 'activeUsers'])->name('active.users');
    Route::get('/suspended-users', [AdminController::class, 'suspendedUsers'])->name('suspended.users');
    Route::get('/pending-verification-users', [AdminController::class, 'pendingVerificationUsers'])->name('pending.verification.users');
    Route::get('/user/kyc', [AdminController::class, 'userKyc'])->name('users.kyc');
    Route::get('/kyc/configuaration', [AdminController::class, 'KYCConfiguration'])->name('kyc.configure');
    Route::get('/user/roles', [AdminController::class, 'userRoles'])->name('users.role')->middleware('admin.permission:manage user roles');
    Route::post('/roles', [AdminController::class, 'saverole'])->name('roles.store')->middleware('admin.permission:manage user roles');
    Route::get('/user/permission/assign', [AdminController::class, 'userPermission'])->name('users.permission')->middleware('admin.permission:manage user roles');
    Route::get('/{id}/permissions', [AdminController::class, 'permissions'])->name('admins.permissions')->middleware('admin.permission:manage user roles');

    // Tier 1
    Route::get('/tier-1', [KycManagementController::class, 'usersInTier1'])->name('admin.kyc.tier1');
    Route::get('/tier-1/data', [KycManagementController::class, 'usersInTier1Data'])->name('admin.kyc.tier1.data');

    // Tier 2
    Route::get('/tier-2', [KycManagementController::class, 'usersInTier2'])->name('admin.kyc.tier2');
    Route::get('/tier-2/data', [KycManagementController::class, 'usersInTier2Data'])->name('admin.kyc.tier2.data');

    // Tier 3
    Route::get('/tier-3', [KycManagementController::class, 'usersInTier3'])->name('admin.kyc.tier3');
    Route::get('/tier-3/data', [KycManagementController::class, 'usersInTier3Data'])->name('admin.kyc.tier3.data');

    // Unified Modal Fetcher
    Route::get('/user/{id}/details', [KycManagementController::class, 'getKycDetails'])->name('admin.kyc.user.details');


    Route::prefix('flights')->name('admin.flights.')->group(function () {
        Route::get('/', [FlightManagementController::class, 'index'])->name('index');
        Route::get('/data', [FlightManagementController::class, 'getTransactionsData'])->name('data');
        Route::get('/{id}/details', [FlightManagementController::class, 'getBookingDetails'])->name('details');
        Route::post('/{id}/mark-ticketed', [FlightManagementController::class, 'markManuallyTicketed'])->name('mark-ticketed');
        Route::post('/{id}/verified-refund', [FlightManagementController::class, 'processVerifiedRefund'])->name('verified-refund');
    });

    Route::prefix('restricted-users')->name('admin.restricted-users.')->middleware(['auth:admin'])->group(function () {
        Route::get('/', [RestrictedUserController::class, 'index'])->name('index');
        Route::get('/data', [RestrictedUserController::class, 'getData'])->name('data');
        Route::get('/{id}/details', [RestrictedUserController::class, 'details'])->name('details');
        Route::get('/{id}/transactions', [RestrictedUserController::class, 'transactionsIndex'])->name('transactions');
        Route::get('/{id}/transactions/data', [RestrictedUserController::class, 'getTransactionsData'])->name('transactions.data');
        Route::post('/{id}/migrate', [RestrictedUserController::class, 'migrateUser'])->name('migrate')->middleware('admin.permission:manage migrations|manage settings');
    });

    Route::prefix('conversions')->name('admin.conversions.')->group(function () {
        Route::get('/', [FxConversionManagementController::class, 'index'])->name('index');
        Route::get('/data', [FxConversionManagementController::class, 'getData'])->name('data');
    });

    /**
     * Admin Users & Permissions
     */
    Route::post('/admin/users', [AdminController::class, 'saveAdminUser'])->name('admin.users.store')->middleware('admin.permission:manage user roles');
    Route::post('/admin/users/permissions', [AdminController::class, 'updatePermissions'])->name('admin.users.permissions.update')->middleware('admin.permission:manage user roles');
    Route::post('/delete-users/{id}', [AdminController::class, 'destroy'])->name('admin.users.destroy')->middleware('admin.permission:manage user roles');
    Route::post('/admin/users/{user}/toggle-restrict', [AdminController::class, 'toggleRestrict'])->name('admin.users.toggle-restrict')->middleware('admin.permission:view all users|manage kyc');
    Route::post('/admin/users/{user}/toggle-ban', [AdminController::class, 'toggleBan'])->name('admin.users.toggle-ban')->middleware('admin.permission:view all users|manage kyc');
    Route::get('/deleted-users', [AdminController::class, 'deletedUsers'])->name('admin.users.deleted');
    Route::get('/deleted-users/data', [AdminController::class, 'deletedUsersData'])->name('admin.users.deleted.data');
    Route::delete('/admin/users/{id}/soft-delete', [AdminController::class, 'softDeleteUser'])->name('admin.users.soft-delete');
    Route::post('/admin/users/{id}/restore', [AdminController::class, 'restoreUser'])->name('admin.users.restore');
    Route::patch('/admin/users/{user}/tier', [AdminController::class, 'updateUserTier'])->name('admin.user.update-tier')->middleware('admin.permission:manage kyc');
    Route::patch('/admin/users/{user}/email', [AdminController::class, 'updateUserEmail'])
        ->name('admin.user.update-email')
        ->middleware('admin.permission:manage kyc');
    Route::patch('/admin/users/{user}/tier', [AdminController::class, 'updateUserTier'])->name('admin.user.update-tier');
    Route::put('/admin/users/{user}', [AdminController::class, 'updateUser'])->name('admin.users.update');
    /**
     * Activity Logs
     */
    Route::get('/activity/logs', [AdminController::class, 'ActivityLogs'])->name('users.activity');
    Route::get('/admin/activity/logs/{id}', [AdminController::class, 'adminActivityLogs'])->name('admins.activity.logs');
    Route::get('/user/activity/info/{id}', [AdminController::class, 'ActivityLogsDetails'])->name('users.log-details');
    Route::delete('/admin/delete-users/{id}', [AdminController::class, 'deleteUser'])
        ->name('admins.delete')->middleware(['auth:admin', 'admin.permission:manage user roles']);

    /**
     * Transaction Management
     */
    Route::get('/transaction-fee', [AdminController::class, 'getTransactionFees'])->name('transaction.fee');
    Route::get('/deliveries-fee', [AdminController::class, 'getDeliveryFees'])->name('delivery.fee');
    Route::get('/configure-payment-gateway', [TransactionFeeController::class, 'PaymentConfiguration'])->name('configure-payment');
    Route::post('/transaction-fee/update', [TransactionFeeController::class, 'updateTransactionFee'])->name('transaction-fee.update')->middleware('admin.permission:manage settings');
    Route::put('/deliveries-fee/update', [TransactionFeeController::class, 'updateDeliveryFee'])->name('delivery-fee.update')->middleware('admin.permission:manage settings');
    Route::delete('/transaction-fee/{id}', [TransactionFeeController::class, 'deleteFee'])->name('transaction-fee.destroy')->middleware('admin.permission:manage settings');
    Route::delete('/deliveries-fee/{id}', [TransactionFeeController::class, 'deleteDeliveryFee'])->name('delivery-fee.destroy')->middleware('admin.permission:manage settings');
    Route::get('/tier-settings', [AdminController::class, 'tierSettings'])->name('tier_settings');
    Route::get('/set-dollar-rate', [AdminController::class, 'setDollarRate'])->name('dollar_rate');
    Route::get('/set-preferred-provider', [AdminController::class, 'setProvider'])->name('set_preferred_provider');
    Route::post('/save-dollar-rate', [AdminController::class, 'saveDollarRate'])->name('save_dollar_rate')->middleware('admin.permission:manage settings');
    Route::get('/epin-rates', [EpinRateController::class, 'index'])->name('all.epin.rate');
    Route::post('/set-ecard-rate', [EpinRateController::class, 'storeOrUpdate'])->name('store.epin.rate')->middleware('admin.permission:manage settings');
    Route::delete('/ecard-rate/{id}', [EpinRateController::class, 'destroy'])->name('epin-rate.destroy')->middleware('admin.permission:manage settings');
    Route::post('/tiers', [AdminController::class, 'updateTier'])->name('tiers.update')->middleware('admin.permission:manage settings');
    Route::post('/save-transfer-fee', [TransactionFeeController::class, 'saveTransferFee'])->name('save.transfer.fee')->middleware('admin.permission:manage settings');
    Route::post('/settings/safehaven-sweep', [AdminController::class, 'saveSafeHavenSweepSettings'])->name('save.safehaven.sweep')->middleware('admin.permission:manage settings');
    Route::post('/settings/new-device-policy', [AdminController::class, 'saveNewDevicePolicy'])->name('admin.settings.new-device-policy')->middleware('admin.permission:manage settings');
    Route::post('/settings/nomba-config', [AdminController::class, 'saveNombaAccountSettings'])->name('save.nomba.config')->middleware('admin.permission:manage settings');
    Route::post('/save-deposit-fee', [TransactionFeeController::class, 'saveTransferFeeDeposit'])->name('save.deposit.fee')->middleware('admin.permission:manage settings');
    Route::post('/save-transaction-fee', [TransactionFeeController::class, 'saveTransactionFee'])->name('transaction-fee.store')->middleware('admin.permission:manage settings');
    Route::post('/save-deliveries-fee', [TransactionFeeController::class, 'saveDeliveryFee'])->name('delivery-fee.store')->middleware('admin.permission:manage settings');
    Route::get('/all-transaction', [AdminController::class, 'allTransactions'])->name('all.transactions');
    Route::get('/transactions/data', [AdminController::class, 'getTransactionsData'])->name('transactions.data');
    Route::get('/transactions/search', [AdminController::class, 'searchTransactions'])->name('transactions.search');
//    Route::get('/transactions/all', [AdminController::class, 'allTransactions'])->name('your.route.name');
    Route::get('/pending-transaction', [AdminController::class, 'pendingTransactions'])->name('pending.transactions');
    Route::get('/failed-transaction', [AdminController::class, 'failedTransactions'])->name('failed.transactions');
    Route::get('/successful-transaction', [AdminController::class, 'successfulTransactions'])->name('successful.transactions');
    Route::get('/report-transaction', [AdminController::class, 'reportTransactions'])->name('transactions.report');
    Route::get('/transactions-bank-transfers', [AdminController::class, 'TransactionHistory'])->name('bank.transfers');
    Route::post('/user/save-provider', [AdminController::class, 'savePreferredProvider'])->name('user.save-provider')->middleware('admin.permission:manage settings');
    Route::post('/save/tier/configuaration', [AdminController::class, 'saveTierThreeVerificationMode'])->name('kyc_configuaration_settings')->middleware('admin.permission:manage kyc|manage settings');

    /**
     * Wallet Management
     */
    Route::get('/wallet-overview', [AdminController::class, 'walletOverview'])->name('wallet-report');
    Route::get('/wallet-funding', [AdminController::class, 'walletFund'])->name('wallet-funding');
    Route::post('/admin/fund-wallet', [AdminWalletTransactionController::class, 'fund'])->name('admin.wallet.fund')->middleware('admin.permission:view wallet funding');
    Route::get('/wallet-transactions/{id}', [AdminController::class, 'walletTransactions'])->name('wallet-transactions');


    /**
     * Fraud & Analysis
     */
    Route::get('/user-transaction-fraud-checks', [AdminController::class, 'walletTransactionFraudChecks'])->name('wallet-transactions.fraud.checks');
    Route::get('/fraud-checks-history', [AdminController::class, 'walletTransactionFraudChecksHistory'])->name('fraud.transaction.history');
    Route::get('/transaction-report-analysis', [AdminController::class, 'TransactionReportAnalysis'])->name('transaction-report-analysis');

    /**
     * Broadcast Notifications
     */
    Route::get('/broadcast-message', [AdminController::class, 'broadcastMessage'])->name('broadcast-message');
    Route::get('/all-broadcast-message', [AdminController::class, 'BroadcasterMessage'])->name('all-broadcast-message');
    Route::get('/dashboard/broadcast-message', [AdminController::class, 'broadcastMessage'])->name('dashboard.broadcast.message');
    Route::post('/dashboard/broadcast/send', [PushNotificationController::class, 'sendBroadcast'])->name('dashboard.broadcast.send')->middleware('admin.permission:send announcements');

    Route::prefix('push-notification/settings')->name('admin.push-notification.settings.')->group(function () {
        Route::get('/', [PushNotificationController::class, 'settings'])->name('index');
        Route::post('/', [PushNotificationController::class, 'saveSettings'])->name('save');
        Route::delete('/', [PushNotificationController::class, 'deleteSettings'])->name('delete');
        Route::post('/test', [PushNotificationController::class, 'sendTestPush'])->name('test');
    });


    /**
     * Announcement Notifications
     */
    Route::get('/announcement-message', [AdminController::class, 'allAnnoucement'])->name('announcement');
    Route::post('/send', [AdminController::class, 'sendAnnouncement'])->name('send_announcement')->middleware('admin.permission:send announcements');
    Route::get('/delete/announcement/{id}', [AdminController::class, 'delete'])->name('delete_announcement')->middleware('admin.permission:send announcements');

    /**
     * AJAX API Endpoints
     */
    Route::get('/api/users/dropdown', [PushNotificationController::class, 'getUsersForDropdown'])->name('api.users.dropdown');
    Route::get('/api/users', [PushNotificationController::class, 'getUsers'])->name('api.users');

    /**
     * Admin Profile
     */
    Route::get('/profile', [ProfileController::class, 'index'])->name('user.settings');
    Route::post('/profile/update', [ProfileController::class, 'updateProfile'])->name('admin.profile.update');
    Route::post('/profile/change-password', [ProfileController::class, 'changePassword'])->name('admin.profile.change-password');

    /**
     * Admin Notifications
     */
    Route::get('/notification', [AdminController::class, 'notification'])->name('user.notification');


    Route::get('/airtime-to-cash', [NetworkProviderController::class, 'index'])->name('airtime_to_cash');
    Route::get('/airtime-to-cash-records', [NetworkProviderController::class, 'allRecords'])->name('airtime_to_cash_records');
    Route::post('/network-provider', [NetworkProviderController::class, 'store'])->name('admin.network-provider.store')->middleware('admin.permission:manage airtime to cash');
    Route::put('/network-provider/{id}', [NetworkProviderController::class, 'update'])->name('admin.network-provider.update')->middleware('admin.permission:manage airtime to cash');
    Route::patch('/network-provider/{id}/toggle', [NetworkProviderController::class, 'toggle'])->name('admin.network-provider.toggle')->middleware('admin.permission:manage airtime to cash');
    Route::delete('/network-provider/{id}', [NetworkProviderController::class, 'destroy'])->name('admin.network-provider.destroy')->middleware('admin.permission:manage airtime to cash');

    // Additional utility routes
    Route::get('/network-providers/active', [NetworkProviderController::class, 'getActiveProviders'])->name('admin.network-provider.active');
    Route::post('/network-provider/calculate-amount', [NetworkProviderController::class, 'calculateAmount'])->name('admin.network-provider.calculate');
    Route::patch('/network-provider/approve-transfer/{id}', [NetworkProviderController::class, 'approveTransfer'])->name('network-provider.approve-transfer')->middleware('admin.permission:manage airtime to cash');
    Route::patch('/network-provider/reject-transfer/{id}', [NetworkProviderController::class, 'rejectTransfer'])->name('network-provider.reject-transfer')->middleware('admin.permission:manage airtime to cash');
    Route::delete('/network-provider/delete-transfer/{id}', [NetworkProviderController::class, 'deleteTransfer'])->name('network-provider.delete-transfer')->middleware('admin.permission:manage airtime to cash');
    #banner page

    Route::get('/banners', [BannerController::class, 'index'])->name('banners.index');
    Route::post('/banners/upload', [BannerController::class, 'uploadBanner'])->name('banners.upload')->middleware('admin.permission:manage banners');
    Route::patch('/banners/{id}/activate', [BannerController::class, 'activate'])->name('banners.activate')->middleware('admin.permission:manage banners');
    Route::patch('/banners/{id}/deactivate', [BannerController::class, 'deactivate'])->name('banners.deactivate')->middleware('admin.permission:manage banners');
    Route::delete('/banners/{id}', [BannerController::class, 'delete'])->name('banners.delete')->middleware('admin.permission:manage banners');


    # Referrals
    Route::get('/email/', [EmailController::class, 'index'])->name('emails.index');
    Route::post('/mass-email', [EmailController::class, 'send'])->name('admin.send_mass_email')->middleware('admin.permission:send announcements');


    Route::get('/admin/referral', [ReferralManagementController::class, 'index'])->name('rewards.index');
    Route::get('/admin/referral/data', [ReferralManagementController::class, 'data'])->name('rewards.data');
    Route::get('/admin/details/{id}', [ReferralManagementController::class, 'details'])->name('rewards.details');
    Route::post('/referral/save-fee', [ReferralManagementController::class, 'saveReferralFee'])->name('referral.saveFee')->middleware('admin.permission:manage settings');

    Route::get('/set-payment-services', [AdminController::class, 'getPaymentServices'])->name('set_payment_services');
    Route::delete('/admin/services/rates/{id}', [AdminController::class, 'deleteServiceCharge'])->name('delete.service.charge')->middleware('admin.permission:manage settings');
    Route::post('/services/rates/store', [AdminController::class, 'saveServiceCharges'])->name('store.service.rates')->middleware('admin.permission:manage settings');

    //GiftCards
    Route::get('/gift-cards', [AdminController::class, 'getGiftCards'])->name('gift-cards');
    Route::get('/gift-card/listing', [AdminController::class, 'getGiftCardListing'])->name('gift-cards.listing');
    Route::post('/gift-card/listing', [GiftCardController::class, 'store'])->name('gift-cards.listing.store')->middleware('admin.permission:manage gift-cards');
    Route::put('/gift-card/listing/{giftCardList}', [GiftCardController::class, 'update'])->name('gift-cards.listing.update')->middleware('admin.permission:manage gift-cards');
    Route::delete('/gift-card/listing/{giftCardList}', [GiftCardController::class, 'destroy'])->name('gift-cards.listing.destroy')->middleware('admin.permission:manage gift-cards');

    Route::get('/gift-card/categories', [GiftCardCategoryController::class, 'index'])->name('gift-cards.categories');
    Route::post('/gift-card/categories', [GiftCardCategoryController::class, 'store'])->name('gift-cards.categories.store')->middleware('admin.permission:manage gift-cards');
    Route::put('/gift-card/categories/{category}', [GiftCardCategoryController::class, 'update'])->name('gift-cards.categories.update')->middleware('admin.permission:manage gift-cards');
    Route::delete('/gift-card/categories/{category}', [GiftCardCategoryController::class, 'destroy'])->name('gift-cards.categories.destroy')->middleware('admin.permission:manage gift-cards');
    Route::get('/gift-cards/{id}', [AdminController::class, 'show'])->name('gift-cards.show');
    Route::post('/gift-cards/approve', [GiftCardController::class, 'confirm'])->name('gift-cards.approve')->middleware('admin.permission:manage gift-cards');
    Route::post('/gift-cards/reject', [GiftCardController::class, 'reject'])->name('gift-cards.reject')->middleware('admin.permission:manage gift-cards');


        Route::get('/virtual-card-settings', [VirtualCardSettingsController::class, 'index'])->name('settings.index');
        Route::get('/virtual-card-tranx/{user_id}', [VirtualCardSettingsController::class, 'virtualCardsTransactions'])->name('card.trnx');
        Route::get('virtual-card/users', [VirtualCardSettingsController::class, 'virtualCards'])->name('all.virtual.users');
        Route::get('virtual-card/deletion/requests', [VirtualCardSettingsController::class, 'virtualCardDeletionRequest'])->name('virtual.deletion.request');
    Route::delete('delete/virtual_card/{id}', [VirtualCardSettingsController::class, 'deleteVirtualCardRequest'])
        ->name('process.virtual.card')->middleware('admin.permission:manage virtual cards');

    Route::post('/save-virtual-card-settings', [VirtualCardSettingsController::class, 'store'])->name('settings.store')->middleware('admin.permission:manage virtual cards|manage settings');

        Route::get('/settings/api/all', [VirtualCardSettingsController::class, 'getAllSettings'])->name('settings.api.all');

        Route::get('/settings/api/{settingType}', [VirtualCardSettingsController::class, 'getSetting'])->name('settings.api.get');

        Route::get('admin/virtual-card-settings', [VirtualCardSettingsController::class, 'index'])
        ->name('admin.virtual-card.settings.index');

        Route::post('admin/virtual-card-settings', [VirtualCardSettingsController::class, 'store'])
        ->name('admin.virtual-card.settings.store')->middleware('admin.permission:manage virtual cards|manage settings');


    Route::get('migration/refunds', [MigrationRefundsController::class, 'index'])->name('migration_refunds');


    Route::get('/esim/settings', [EsimSettingsController::class, 'index'])->name('esim.settings.index');
    Route::post('/esim/settings', [EsimSettingsController::class, 'updateEsimSettings'])->name('esim.settings.update')->middleware('admin.permission:manage esim|manage settings');

        // Naira Cards Management
        Route::prefix('naira-cards')->name('naira-cards.')->group(function () {
            Route::get('/', [NairaCardController::class, 'index'])->name('index');
            Route::get('/{id}', [NairaCardController::class, 'show'])->name('show');
            Route::post('/{id}/delivery/update-status', [NairaCardController::class, 'updateStatus'])->name('delivery.update-status')->middleware('admin.permission:manage naira cards');
            Route::post('/{id}/card/update-status', [NairaCardController::class, 'deactivateCard'])->name('card.update-status')->middleware('admin.permission:manage naira cards');
            Route::get('/{id}/view-card', [NairaCardController::class, 'viewCard'])->name('view-card');
            Route::get('/transactions/all', [NairaCardController::class, 'transactions'])->name('transactions');
            Route::get('/transactions/fee', [NairaCardController::class, 'getTransactionFees'])->name('transactions.fees');
        });

    Route::get('/bill-payment-revenues', [\App\Http\Controllers\v1\Admin\RevenueBillController::class, 'index'])->name('bill.payment.revenue');
    Route::get('/transaction-revenues', [PlatformRevenueController::class, 'transactionRevenue'])->name('payment.revenue');
    Route::get('/virtual-cards', [PlatformRevenueController::class, 'virtualCardRevenue'])->name('virtual.revenue');
    Route::get('/account-deletion', [AccountDeletionAdminController::class, 'index'])->name('admin.account-deletion.index');
    Route::get('/account-deletion/{id}', [AccountDeletionAdminController::class, 'show'])->name('admin.account-deletion.show');
    Route::post('/account-deletion/{id}/approve', [AccountDeletionAdminController::class, 'approve'])->name('admin.account-deletion.approve')->middleware('admin.permission:manage account deletions');
    Route::post('/account-deletion/{id}/reject', [AccountDeletionAdminController::class, 'reject'])->name('admin.account-deletion.reject')->middleware('admin.permission:manage account deletions');
    Route::delete('/account-deletion/{id}/permanent-delete', [AccountDeletionAdminController::class, 'permanentDelete'])->name('admin.account-deletion.permanent-delete')->middleware('admin.permission:manage account deletions');
    Route::get('/rewards/transactions', [RewardsController::class, 'transactions'])->name('rewards.transactions');



    # Crypto Management Routes
        Route::prefix('crypto')->group(function () {
        Route::get('/providers/add', [CryptoController::class, 'createProvider'])->name('crypto.providers.add');
        Route::post('/providers/store', [CryptoController::class, 'storeProvider'])->name('crypto.providers.store')->middleware('admin.permission:manage settings');
        Route::get('/transactions', [CryptoController::class, 'viewTransactions'])->name('crypto.transactions.view');
        Route::get('/transactions/{id}', [CryptoController::class, 'showTransaction'])->name('crypto.transactions.show');
        Route::delete('/providers/{id}', [CryptoController::class, 'destroyProvider'])->name('crypto.providers.destroy')->middleware('admin.permission:manage settings');
            Route::post('/approve/{id}', [CryptoController::class, 'approveTransaction'])->name('crypto.transactions.approve')->middleware('admin.permission:manage settings');
            Route::post('/reject/{id}', [CryptoController::class, 'rejectTransaction'])->name('crypto.transactions.reject')->middleware('admin.permission:manage settings');
            Route::put('/providers/{id}', [CryptoController::class, 'update'])->name('crypto.providers.update')->middleware('admin.permission:manage settings');

    });



    // Revenue Sweeps & Reconciliation Routes
    Route::prefix('revenue-sweeps')->name('revenue.sweeps.')->group(function () {
        Route::get('/', [RevenueSweepController::class, 'index'])->name('index');
        Route::get('/data', [RevenueSweepController::class, 'sweepsData'])->name('data');
        Route::get('/discrepancies/data', [RevenueSweepController::class, 'discrepanciesData'])->name('discrepancies.data');

        // Operational Actions (wired to VTPassSettlementService with admin audit trail)
        Route::post('/{id}/reconcile', [RevenueSweepController::class, 'reconcileSweep'])->name('reconcile')->middleware('admin.permission:view revenues|manage settings');
        Route::post('/{id}/retry', [RevenueSweepController::class, 'retrySweep'])->name('retry')->middleware('admin.permission:view revenues|manage settings');
        Route::post('/reconcile-bulk', [RevenueSweepController::class, 'reconcileBulk'])->name('reconcile.bulk')->middleware('admin.permission:view revenues|manage settings');
        Route::post('/revenue-sweeps/{id}/reconcile', [RevenueSweepController::class, 'reconcileSweep'])->name('revenue.sweeps.reconcile')->middleware('admin.permission:view revenues|manage settings');
        Route::post('/revenue-sweeps/{id}/retry', [RevenueSweepController::class, 'retrySweep'])->name('revenue.sweeps.retry')->middleware('admin.permission:view revenues|manage settings');

        Route::get('/analytics', [RevenueSweepController::class, 'analytics'])->name('analytics');
        Route::get('/analytics/data', [RevenueSweepController::class, 'analyticsData'])->name('analytics.data');

        Route::post('/users/{user}/reconcile', [RevenueSweepController::class, 'reconcileUserWallet'])
            ->name('users.reconcile')
            ->middleware('admin.permission:view revenues|manage settings');
        Route::post('/users/{user}/force-sync', [RevenueSweepController::class, 'forceSyncUserWallet'])
            ->name('users.force-sync')
            ->middleware('admin.permission:view revenues|manage settings');
        // Financial Discrepancy Resolution
        Route::post('/discrepancies/{id}/resolve', [RevenueSweepController::class, 'resolveDiscrepancy'])->name('discrepancies.resolve')->middleware('admin.permission:view revenues|manage settings');
    });



    // User Disbursements & Reimbursement Reconciliation Routes
    Route::prefix('user-disbursements')->name('user.disbursements.')->group(function () {
        Route::get('/', [UserDisbursementController::class, 'index'])->name('index');
        Route::get('/data', [UserDisbursementController::class, 'disbursementsData'])->name('data');
        Route::get('/discrepancies/data', [UserDisbursementController::class, 'discrepanciesData'])->name('discrepancies.data');

        // Operational Actions (wired to SafeHavenDisbursementService with admin audit trail)
        Route::post('/{id}/reconcile', [UserDisbursementController::class, 'reconcileDisbursement'])->name('reconcile')->middleware('admin.permission:view revenues|manage settings');
        Route::post('/{id}/retry', [UserDisbursementController::class, 'retryDisbursement'])->name('retry')->middleware('admin.permission:view revenues|manage settings');
        Route::post('/reconcile-bulk', [UserDisbursementController::class, 'reconcileBulk'])->name('reconcile.bulk')->middleware('admin.permission:view revenues|manage settings');

        // Analytics & Reports
        Route::get('/analytics', [UserDisbursementController::class, 'analytics'])->name('analytics');
        Route::get('/analytics/data', [UserDisbursementController::class, 'analyticsData'])->name('analytics.data');

        // Financial Discrepancy Resolution
        Route::post('/discrepancies/{id}/resolve', [UserDisbursementController::class, 'resolveDiscrepancy'])->name('discrepancies.resolve')->middleware('admin.permission:view revenues|manage settings');
    });

});


Route::middleware('admin.auth')->group(function () {
    Route::post('/settings/alert-email', [AdminController::class, 'updateAlertEmail'])->name('admin.settings.alert-email')->middleware('admin.permission:manage settings');
    Route::post('/settings/treshold', [AdminController::class, 'updateVirtualCardThresholdBalance'])->name('admin.settings.update_treshold')->middleware('admin.permission:manage settings');

    // AJAX routes
    Route::get('/users/data', [AdminController::class, 'getUsersData'])->name('users.data');
    Route::post('/users/bulk-delete', [AdminController::class, 'bulkDeleteUsers'])->name('users.bulkDelete')->middleware('admin.permission:manage user roles');
    Route::get('/balance/migration', [MigrationRefundsController::class, 'getMigrationUsersData'])->name('balance_migration');
    Route::get('/active/users/data', [AdminController::class, 'getAllActiveUsers'])->name('active.users.data');
    Route::get('/inactive/users/data', [AdminController::class, 'getAllInActiveUsers'])->name('inactive.users.data');
    Route::get('/activity/logs', [AdminController::class, 'getUsersActivityLogs'])->name('activity.users.logs');
    Route::get('/wallets/data', [AdminController::class, 'getWalletsData'])->name('wallets.data');
    Route::get('/all-transaction/data', [AdminController::class, 'allTransactionsData'])->name('all.transactions.data');
    Route::get('/all-pending-transaction/data', [AdminController::class, 'allPendingTransactions'])->name('pending.transactions.data');
    Route::get('/all-failed-transaction/data', [AdminController::class, 'allFailedTransactions'])->name('failed.transactions.data');
    Route::get('/all-successful-transaction/data', [AdminController::class, 'allSuccessfulTransactions'])->name('successful.transactions.data');
    Route::get('/all-successful-user-transaction/{user_id}', [AdminController::class, 'allUsersTransactions'])->name('users.transactions.data');
    Route::get('/fraud-checks/data', [AdminController::class, 'fraudChecksData'])->name('fraud.checks.data');
    Route::get('/crypto-transaction/data', [CryptoController::class, 'allTransactionsData'])->name('all.crypto.data');
    Route::get('/revenue/data', [\App\Http\Controllers\v1\Admin\RevenueBillController::class, 'getRevenueData'])->name('revenue.data');
    Route::get('/transaction-logs/data', [PlatformRevenueController::class, 'TransactionRevenueData'])->name('transactions.data');
    Route::get('/virtual-cards/data', [PlatformRevenueController::class, 'virtualCardData'])->name('virtual-cards.data');
    Route::get('/analytics/transactions', [TransactionAnalyticsController::class, 'index'])
        ->name('transactions.analytics');
});
