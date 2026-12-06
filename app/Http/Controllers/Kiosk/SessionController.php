<?php

namespace App\Http\Controllers\Kiosk;

use App\Http\Controllers\Controller;
use App\Models\BoothSession;
use App\Models\Frame;
use App\Models\Voucher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;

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

    // Helper: Ambil daftar frame sesuai aturan voucher eksklusif / publik
    private function getAvailableFrames(BoothSession $session)
    {
        $session->load('voucher.frames');

        if ($session->payment_method === 'voucher' && $session->voucher) {
            if ($session->voucher->frames->count() > 0) {
                return $session->voucher->frames;
            }
        }

        return Frame::where('is_public', true)->get();
    }

    // Menampilkan halaman pilih frame awal (sebelum capture)
    public function frameIndex(BoothSession $session)
    {
        // Jika sudah selesai foto, tidak boleh balik pilih frame awal / foto ulang
        if ($session->capture_completed_at) {
            return redirect()->route('kiosk.session.select', ['session' => $session->id]);
        }

        return Inertia::render('Kiosk/SelectFrame', [
            'session' => $session,
            'frames' => $this->getAvailableFrames($session),
        ]);
    }

    // Memproses saat pengunjung memilih satu frame awal
    public function selectFrame(Request $request, BoothSession $session)
    {
        if ($session->capture_completed_at) {
            return redirect()->route('kiosk.session.select', ['session' => $session->id]);
        }

        $validated = $request->validate([
            'frame_id' => 'required|exists:frames,id',
        ]);

        $session->update([
            'frame_id' => $validated['frame_id'],
        ]);

        return redirect()->route('kiosk.capture', ['session' => $session->id]);
    }

    // Halaman Capture (bebas foto 5 menit, terkunci jika capture_completed_at sudah terisi)
    public function capture(BoothSession $session)
    {
        if ($session->capture_completed_at) {
            return redirect()->route('kiosk.session.select', ['session' => $session->id]);
        }

        $session->load('frame');

        if (!$session->frame) {
            return redirect()->route('kiosk.frame.index', ['session' => $session->id]);
        }

        $manifestPath = "sessions/{$session->id}/shots/manifest.json";
        $initialShots = Storage::disk('public')->exists($manifestPath)
            ? json_decode(Storage::disk('public')->get($manifestPath), true) ?? []
            : [];

        return Inertia::render('Kiosk/Capture', [
            'session' => $session,
            'frame' => $session->frame,
            'initialShots' => $initialShots,
        ]);
    }

    // Kunci sesi capture setelah pengunjung selesai foto atau waktu 5 menit habis
    public function finishCapture(BoothSession $session)
    {
        if (!$session->capture_completed_at) {
            $session->update([
                'capture_completed_at' => now(),
            ]);
        }

        return redirect()->route('kiosk.session.select', ['session' => $session->id]);
    }

    // Halaman Pilih Foto & Ganti Frame (tanpa bisa kembali ke sesi foto)
    public function selectPhotos(BoothSession $session)
    {
        $manifestPath = "sessions/{$session->id}/shots/manifest.json";
        $shots = Storage::disk('public')->exists($manifestPath)
            ? json_decode(Storage::disk('public')->get($manifestPath), true)
            : [];

        if (empty($shots)) {
            if ($session->capture_completed_at) {
                return redirect()->route('kiosk.welcome');
            }

            return redirect()->route('kiosk.capture', ['session' => $session->id]);
        }

        // Pastikan sesi terkunci jika pengunjung langsung masuk ke halaman select
        if (!$session->capture_completed_at) {
            $session->update(['capture_completed_at' => now()]);
        }

        $frames = $this->getAvailableFrames($session);
        $session->load('frame');

        return Inertia::render('Kiosk/Select', [
            'session' => $session,
            'frame' => $session->frame ?? $frames->first(),
            'frames' => $frames,
            'shots' => $shots,
        ]);
    }

    public function result(BoothSession $session)
    {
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

        if (
            !$voucher ||
            ($voucher->expires_at && now()->greaterThan($voucher->expires_at)) ||
            ($voucher->quota !== null && $voucher->used_count >= $voucher->quota)
        ) {
            return redirect()->route('kiosk.welcome');
        }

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

        $session->update(['remaining_sessions' => 0]);

        $newSession = BoothSession::create([
            'session_code' => "{$baseCode}-{$nextNumber}",
            'invoice_number' => null,
            'gallery_token' => Str::random(12),
            'payment_method' => 'cashless',
            'payment_status' => 'paid',
            'amount' => 0,
            'max_sessions' => $session->max_sessions,
            'session_number' => $nextNumber,
            'remaining_sessions' => $nextRemaining,
            'voucher_id' => null,
            'paid_at' => now(),
        ]);

        return redirect()->route('kiosk.frame.index', ['session' => $newSession->id]);
    }
}
