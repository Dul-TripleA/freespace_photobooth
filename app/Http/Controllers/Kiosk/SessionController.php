<?php

namespace App\Http\Controllers\Kiosk;

use App\Http\Controllers\Controller;
use App\Models\BoothSession;
use App\Models\Frame;
use App\Models\Voucher;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Illuminate\Validation\ValidationException;
use App\Models\CashlessCode;
use Illuminate\Support\Facades\DB;

use Illuminate\Support\Facades\Cache;

class SessionController extends Controller
{
    public function index()
    {
        return Inertia::render('Kiosk/Home', [
            'initialCashSessionId' => Cache::get('kiosk_cash_session_id'),
        ]);
    }

    public function start(Request $request)
    {
        $request->validate([
            'payment_method' => 'required|string|in:cashless,online,online_pay,voucher',
            'voucher_code' => 'required_if:payment_method,voucher|nullable|string',
        ], [
            'voucher_code.required_if' => 'Masukkan kode voucher terlebih dahulu.',
        ]);

        $method = $request->input('payment_method');

        // 1. JALUR CASHLESS (Klaim sesi yang diaktifkan Admin)
        if ($method === 'cashless') {
            $sessionId = Cache::pull('kiosk_cash_session_id');
            $session = $sessionId ? BoothSession::find($sessionId) : null;

            if (!$session || $session->payment_status === 'paid') {
                return back()->withErrors([
                    'cashless' => 'Sesi pembayaran cash belum diaktifkan atau sudah terpakai.',
                ]);
            }

            $session->update([
                'payment_status' => 'paid',
                'paid_at' => now(),
            ]);

            return redirect()->route('kiosk.frame.index', ['session' => $session->id]);
        }

        // 2. JALUR ONLINE PAY (QRIS Dinamis)
        if (in_array($method, ['online', 'online_pay'])) {
            $basePrice = config('services.static_qris.price', 25000);

            $activeAmounts = BoothSession::whereIn('payment_status', ['pending', 'unpaid'])
                ->where('created_at', '>=', now()->subMinutes(20))
                ->pluck('amount')
                ->toArray();

            do {
                $uniqueCode = random_int(1, 999);
                $amount = $basePrice + $uniqueCode;
            } while (in_array($amount, $activeAmounts));

            $session = BoothSession::create([
                'session_code' => strtoupper(Str::random(8)),
                'invoice_number' => 'QR-' . strtoupper(Str::random(8)),
                'gallery_token' => Str::random(12),
                'payment_method' => $method,
                'payment_status' => 'pending',
                'amount' => $amount,
                'voucher_id' => null,
                'paid_at' => null,
            ]);

            return redirect()->route('kiosk.payment.show', ['session' => $session->id]);
        }

        // 3. JALUR VOUCHER
        $voucherCode = strtoupper(trim($request->input('voucher_code')));
        $voucher = Voucher::where('code', $voucherCode)
            ->where('is_active', true)
            ->first();

        if (!$voucher) {
            return back()->withErrors(['voucher_code' => 'Kode voucher tidak valid.']);
        }

        if ($voucher->expires_at && now()->greaterThan($voucher->expires_at)) {
            return back()->withErrors(['voucher_code' => 'Voucher kedaluwarsa.']);
        }

        if ($voucher->quota !== null && $voucher->used_count >= $voucher->quota) {
            return back()->withErrors(['voucher_code' => 'Kuota voucher habis.']);
        }

        $session = BoothSession::create([
            'session_code' => strtoupper(Str::random(8)),
            'invoice_number' => null,
            'gallery_token' => Str::random(12),
            'payment_method' => 'voucher',
            'payment_status' => 'paid',
            'amount' => 0,
            'voucher_id' => $voucher->id,
            'paid_at' => now(),
        ]);

        return redirect()->route('kiosk.frame.index', ['session' => $session->id]);
    }

    // Menampilkan halaman pilih frame
    public function frameIndex(BoothSession $session)
    {
        // Load relasi voucher beserta frame yang ditautkan kepadanya
        $session->load('voucher.frames');

        // Cek apakah user menggunakan Voucher dan vouchernya ada
        if ($session->payment_method === 'voucher' && $session->voucher) {

            // JIKA VOUCHER PUNYA FRAME KHUSUS = VOUCHER EKSKLUSIF
            if ($session->voucher->frames->count() > 0) {
                // HANYA tampilkan frame yang ditautkan ke voucher ini (Frame publik disembunyikan)
                $frames = $session->voucher->frames;
            }
            // JIKA VOUCHER TIDAK PUNYA FRAME KHUSUS = VOUCHER BIASA / DISKON REGULER
            else {
                // HANYA tampilkan frame publik (Frame eksklusif disembunyikan)
                $frames = Frame::where('is_public', true)->get();
            }
        }
        // JIKA MENGGUNAKAN CASHLESS / ONLINE PAY
        else {
            // HANYA tampilkan frame publik
            $frames = Frame::where('is_public', true)->get();
        }

        return Inertia::render('Kiosk/SelectFrame', [
            'session' => $session,
            'frames' => $frames
        ]);
    }

    // Memproses saat pengunjung memilih satu frame
    public function selectFrame(Request $request, BoothSession $session)
    {
        $validated = $request->validate([
            'frame_id' => 'required|exists:frames,id'
        ]);

        $session->update([
            'frame_id' => $validated['frame_id']
        ]);

        // Lanjut ke halaman kamera (Capture)
        return redirect()->route('kiosk.capture', ['session' => $session->id]);
    }

    public function result(BoothSession $session)
    {
        // Muat relasi frame dan media sekaligus
        $session->load(['frame', 'media']);

        $composite = $session->media->firstWhere('type', 'composite_photo');
        $livePhotos = $session->media->where('type', 'pose_live')->sortBy('pose_number')->values();

        return Inertia::render('Kiosk/Result', [
            'session' => $session,
            'compositePhoto' => $composite ? $composite->file_path : null,
            'livePhotos' => $livePhotos,
        ]);
    }

    public function checkCashSession()
    {
        $sessionId = Cache::get('kiosk_cash_session_id');

        return response()->json([
            'available' => !empty($sessionId),
            'session_id' => $sessionId,
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    public function repeatVoucher(BoothSession $session)
    {
        if ($session->payment_method !== 'voucher' || !$session->voucher_id) {
            return redirect()->route('kiosk.welcome');
        }

        $voucher = Voucher::where('id', $session->voucher_id)
            ->where('is_active', true)
            ->first();

        // Jika voucher sudah nonaktif, kedaluwarsa, atau kuota habis, kembalikan ke halaman awal
        if (
            !$voucher ||
            ($voucher->expires_at && now()->greaterThan($voucher->expires_at)) ||
            ($voucher->quota !== null && $voucher->used_count >= $voucher->quota)
        ) {
            return redirect()->route('kiosk.welcome');
        }

        // Buat sesi baru dengan voucher yang sama
        $newSession = BoothSession::create([
            'session_code' => strtoupper(Str::random(8)),
            'invoice_number' => null,
            'gallery_token' => Str::random(12),
            'payment_method' => 'voucher',
            'payment_status' => 'paid',
            'amount' => 0,
            'voucher_id' => $voucher->id,
            'paid_at' => now(),
        ]);

        // Catatan: jika used_count voucher di aplikasi Anda di-increment di MediaUploadController,
        // biarkan baris di bawah tetap dikomentari. Jika belum ada increment di mana pun, aktifkan baris ini:
        // $voucher->increment('used_count');

        return redirect()->route('kiosk.frame.index', ['session' => $newSession->id]);
    }

    public function nextCashSession(BoothSession $session)
    {
        if ($session->payment_method !== 'cashless' || (int) $session->remaining_sessions <= 0) {
            return redirect()->route('kiosk.welcome');
        }

        $nextRemaining = (int) $session->remaining_sessions - 1;
        $nextNumber = (int) $session->session_number + 1;
        $baseCode = preg_replace('/-\d+$/', '', $session->session_code);

        // Habiskan sisa kuota di sesi lama agar tidak bisa diklik ganda
        $session->update(['remaining_sessions' => 0]);

        $newSession = BoothSession::create([
            'session_code' => "{$baseCode}-{$nextNumber}",
            'invoice_number' => null,
            'gallery_token' => Str::random(12),
            'payment_method' => 'cashless',
            'payment_status' => 'paid',
            'amount' => 0, // Sudah dibayar di sesi 1 agar omzet tidak dobel
            'max_sessions' => $session->max_sessions,
            'session_number' => $nextNumber,
            'remaining_sessions' => $nextRemaining,
            'voucher_id' => null,
            'paid_at' => now(),
        ]);

        return redirect()->route('kiosk.frame.index', ['session' => $newSession->id]);
    }
}
