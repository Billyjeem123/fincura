<?php

use App\Http\Controllers\v1\Auth\PasswordResetController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!!
|
*/
Route::get('/password/change', [PasswordResetController::class, 'showResetForm'])->name('password.change');
Route::post('/password/change', [PasswordResetController::class, 'resetPassword'])->name('change.password')->middleware('throttle:5,1');
// routes/api.php
Route::get('/', function () {
    return response()->json([
        'version' => '<<??',
        'status' => 'running'
    ]);
});

Route::view('/notification', 'notification')->name('notification.view');
Route::get('/migrate', function () {
    try {
        Artisan::call('migrate', ['--force' => true]);
        Artisan::call('config:clear');
        Artisan::call('route:clear');
        Artisan::call('view:clear');
        return response()->json([
            'success' => true,
            'message' => 'Migration and cache clear completed successfully',
        ]);
    } catch (\Throwable $e) {
        return response()->json([
            'success' => false,
            'message' => 'Migration failed',
            'error' => $e->getMessage()
        ], 500);
    }
})->middleware('admin.auth');

//Route::get('/wallet', function () {
//    try {
//        Artisan::call('app:refresh-usdt-wallets');
//
//        return response()->json([
//            'success' => true,
//            'message' => 'UsdtWallet refresh completed successfully',
//            'output'  => Artisan::output(),
//        ]);
//    } catch (\Throwable $e) {
//        return response()->json([
//            'success' => false,
//            'message' => 'UsdtWallet refresh failed',
//            'error' => $e->getMessage()
//        ], 500);
//    }
//});

Route::get('/test-sync', function () {
    // This runs it "right now" in the browser request
    \App\Jobs\DispatchCardSyncs::dispatchSync();
    return "Sync job completed!";
})->middleware('admin.auth');


