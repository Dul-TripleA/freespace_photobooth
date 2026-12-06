<?php

use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\CashlessCodeController;
use App\Http\Controllers\Admin\FrameController;
use App\Http\Controllers\Admin\TransactionController;
use App\Http\Controllers\Admin\VoucherController;
use App\Http\Controllers\Kiosk\MediaUploadController;
use App\Http\Controllers\Kiosk\PaymentController;
use App\Http\Controllers\Kiosk\SessionController;
use App\Http\Controllers\Public\GalleryController;
use App\Models\BoothSession;
use App\Models\CashlessCode;
use App\Models\Frame;
use App\Models\Voucher;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use App\Http\Controllers\Admin\SessionHistoryController;

// 1. Halaman Awal (Animasi Photobooth & Tutorial)
Route::get('/', function () {
    return Inertia::render('Kiosk/Welcome', [
        'accessUrl' => route('kiosk.access'),
    ]);
})->name('kiosk.welcome');

// 2. Grup Route Kiosk
Route::prefix('kiosk')->name('kiosk.')->group(function () {
    // Arahkan '/kiosk' ke '/' agar selalu melewati halaman Welcome terlebih dahulu
    Route::redirect('/', '/')->name('home');

    // Halaman Menu Utama (Access: Cashless / Voucher / Online Pay)
    Route::get('/access', [SessionController::class, 'index'])->name('access');
    Route::post('/session/start', [SessionController::class, 'start'])->name('session.start');

    // Endpoint polling status sesi cash dari Admin
    Route::get('/cash/check', [SessionController::class, 'checkCashSession'])->name('cash.check');

    // Pembayaran QRIS Dinamis
    Route::get('/payment/{session}', [PaymentController::class, 'show'])->name('payment.show');
    Route::get('/payment/{session}/status', [PaymentController::class, 'status'])->name('payment.status');

    // Pemilihan Frame
    Route::get('/session/{session}/frame', [SessionController::class, 'frameIndex'])->name('frame.index');
    Route::post('/session/{session}/frame', [SessionController::class, 'selectFrame'])->name('frame.select');

    // Halaman Capture Kamera
    Route::get('/session/{session}/capture', function (BoothSession $session) {
        $frame = Frame::find($session->frame_id);

        return Inertia::render('Kiosk/Capture', [
            'session' => $session,
            'frame' => $frame,
        ]);
    })->name('capture');

    // Lanjut ke sesi berikutnya (sesi 2/3 atau 3/3) untuk pembayaran Cash
    Route::post('/session/{session}/next-cash', [SessionController::class, 'nextCashSession'])
        ->name('session.next-cash');

    // Endpoint Upload Media
    Route::post('/session/{session}/upload', [MediaUploadController::class, 'upload'])->name('session.upload');

    // Buat sesi baru otomatis dengan voucher yang sama dari halaman Result
    Route::post('/session/{session}/repeat-voucher', [SessionController::class, 'repeatVoucher'])
        ->name('session.repeat-voucher');

    // Halaman Hasil (QR Code & Print)
    Route::get('/session/{session}/result', function (BoothSession $session) {
        $session->load(['frame', 'media', 'voucher']);

        $composite = $session->media->firstWhere('type', 'composite_photo');
        $livePhotos = $session->media->where('type', 'pose_live')->sortBy('pose_number')->values();
        $tokenValue = $session->gallery_token ?? $session->session_code ?? $session->id;

        // Cek apakah sesi ini memakai voucher yang masih aktif & kuotanya masih tersedia
        $canRepeatVoucher = false;
        if ($session->payment_method === 'voucher' && $session->voucher) {
            $voucher = $session->voucher;
            $notExpired = !$voucher->expires_at || !now()->greaterThan($voucher->expires_at);
            $hasQuota = $voucher->quota === null || $voucher->used_count < $voucher->quota;
            $canRepeatVoucher = $voucher->is_active && $notExpired && $hasQuota;
        }

        $canNextCashSession = $session->payment_method === 'cashless'
            && (int) $session->remaining_sessions > 0;

        return Inertia::render('Kiosk/Result', [
            'session' => $session,
            'compositePhoto' => $composite ? $composite->file_path : null,
            'livePhotos' => $livePhotos,
            'galleryUrl' => url('/gallery/' . $tokenValue),
            'canRepeatVoucher' => $canRepeatVoucher,
            'canNextCashSession' => $canNextCashSession,
        ]);
    })->name('result');
    Route::post('/session/{session}/shot', [MediaUploadController::class, 'storeShot'])
        ->name('session.shot');
    Route::post('/session/{session}/finish-capture', [SessionController::class, 'finishCapture'])
        ->name('session.finish-capture');
    Route::get('/session/{session}/select', [SessionController::class, 'selectPhotos'])
        ->name('session.select');
});

// 3. Webhook Pembayaran QRIS
Route::post('/webhooks/qris-static', [PaymentController::class, 'webhook'])->name('webhooks.qris.static');

// 4. Halaman Galeri Publik (Diakses dari HP saat scan QR Code)
Route::get('/gallery/{token?}', [GalleryController::class, 'show'])->name('gallery.show');

// 5. Route Admin (Proteksi 2 Lapis Kode)
Route::prefix('admin')->name('admin.')->group(function () {
    // 5A. Pintu Masuk Kode Admin (tanpa username)
    Route::get('/login', [AdminAuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AdminAuthController::class, 'login'])
        ->middleware('throttle:10,1')
        ->name('login.submit');

    // 5B. Semua Menu Admin (wajib lolos Kode Admin)
    Route::middleware('admin.access')->group(function () {
        Route::post('/logout', [AdminAuthController::class, 'logout'])->name('logout');

        // Pintu Masuk Kode Khusus Transaksi
        Route::get('/transactions/unlock', [AdminAuthController::class, 'showTransactionUnlock'])
            ->name('transactions.unlock');
        Route::post('/transactions/unlock', [AdminAuthController::class, 'unlockTransaction'])
            ->middleware('throttle:10,1')
            ->name('transactions.unlock.submit');
        Route::post('/transactions/lock', [AdminAuthController::class, 'lockTransaction'])
            ->name('transactions.lock');

        // Control Center / Dashboard
        Route::get('/', function () {
            $todayPaid = BoothSession::whereDate('created_at', today())
                ->where('payment_status', 'paid');

            return Inertia::render('Admin/Index', [
                'stats' => [
                    'frames_count' => Frame::count(),
                    'vouchers_count' => Voucher::where('is_active', true)->count(),
                    'cashless_codes_count' => CashlessCode::where('is_used', false)->count(),
                    'today_sessions' => (clone $todayPaid)->count(),
                    'today_qris_revenue' => (int) (clone $todayPaid)
                        ->whereIn('payment_method', ['online', 'online_pay'])
                        ->sum('amount'),
                    'total_sessions' => BoothSession::where('payment_status', 'paid')->count(),
                ],
            ]);
        })->name('dashboard');

        // Kelola Frame
        Route::get('/frames', [FrameController::class, 'index'])->name('frames.index');
        Route::post('/frames', [FrameController::class, 'store'])->name('frames.store');
        Route::delete('/frames/{id}', [FrameController::class, 'destroy'])->name('frames.destroy');

        // Kelola Voucher
        Route::get('/vouchers', [VoucherController::class, 'index'])->name('vouchers.index');
        Route::post('/vouchers', [VoucherController::class, 'store'])->name('vouchers.store');
        Route::delete('/vouchers/{voucher}', [VoucherController::class, 'destroy'])->name('vouchers.destroy');
        Route::patch('/vouchers/{voucher}/toggle', [VoucherController::class, 'toggleActive'])->name('vouchers.toggle');

        // Kelola & Aktivasi Sesi Pembayaran Cash
        Route::get('/cashless-codes', [CashlessCodeController::class, 'index'])->name('cashless-codes.index');
        Route::post('/cashless-codes', [CashlessCodeController::class, 'store'])->name('cashless-codes.store');
        Route::post('/cashless-codes/{session}/activate', [CashlessCodeController::class, 'activate'])->name('cashless-codes.activate');
        Route::post('/cashless-codes/deactivate', [CashlessCodeController::class, 'deactivate'])->name('cashless-codes.deactivate');
        Route::delete('/cashless-codes/{session}', [CashlessCodeController::class, 'destroy'])->name('cashless-codes.destroy');

        // 5C. Khusus Menu Transaksi (wajib lolos Kode Admin + Kode Transaksi)
        Route::middleware('admin.transaction')->group(function () {
            Route::get('/transactions', [TransactionController::class, 'index'])->name('transactions.index');
            Route::get('/transactions/export', [TransactionController::class, 'export'])->name('transactions.export');
        });

        // Riwayat Sesi & Print Manual (Recovery Auto-Print)
        Route::get('/session-history', [SessionHistoryController::class, 'index'])
            ->name('session-history.index');
    });
});
