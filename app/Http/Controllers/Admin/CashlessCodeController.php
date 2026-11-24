<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BoothSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Inertia;

class CashlessCodeController extends Controller
{
    public function index()
    {
        $activeSessionId = Cache::get('kiosk_cash_session_id');

        $sessions = BoothSession::where('payment_method', 'cashless')
            ->where('session_number', 1) // Tampilkan kode sesi utama saja agar daftar rapi
            ->latest()
            ->take(30)
            ->get()
            ->map(function ($s) use ($activeSessionId) {
                $status = 'standby';
                if ($s->payment_status === 'paid') {
                    $status = 'used';
                } elseif ($s->id === $activeSessionId) {
                    $status = 'active';
                }

                return [
                    'id' => $s->id,
                    'session_code' => $s->session_code,
                    'amount' => (int) $s->amount,
                    'max_sessions' => (int) ($s->max_sessions ?? 1),
                    'status' => $status,
                    'created_at' => $s->created_at->format('d M Y, H:i'),
                    'paid_at' => $s->paid_at ? \Carbon\Carbon::parse($s->paid_at)->format('H:i') : null,
                ];
            });

        return Inertia::render('Admin/CashlessCodes/Index', [
            'sessions' => $sessions,
            'activeSessionId' => $activeSessionId,
            'defaultPrice' => (int) config('services.static_qris.price', 25000),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'amount' => 'required|integer|min:0',
            'max_sessions' => 'required|integer|min:1|max:3',
            'activate_now' => 'boolean',
        ]);

        $maxSessions = (int) $request->input('max_sessions', 1);

        $session = BoothSession::create([
            'session_code' => 'CSH-' . strtoupper(Str::random(6)),
            'invoice_number' => null,
            'gallery_token' => Str::random(12),
            'payment_method' => 'cashless',
            'payment_status' => 'pending',
            'amount' => (int) $request->input('amount'),
            'max_sessions' => $maxSessions,
            'session_number' => 1,
            'remaining_sessions' => $maxSessions - 1, // Sisa sesi berikutnya setelah sesi 1 selesai
            'voucher_id' => null,
            'paid_at' => null,
        ]);

        if ($request->boolean('activate_now')) {
            Cache::put('kiosk_cash_session_id', $session->id, now()->addMinutes(30));
            return back()->with('success', "Sesi {$session->session_code} ({$maxSessions}x foto) dibuat dan langsung diaktifkan.");
        }

        return back()->with('success', "Sesi {$session->session_code} ({$maxSessions}x foto) berhasil dibuat (Standby).");
    }
    
    public function activate(BoothSession $session)
    {
        if ($session->payment_status === 'paid') {
            return back()->withErrors(['session' => 'Sesi ini sudah terpakai dan tidak bisa diaktifkan lagi.']);
        }

        Cache::put('kiosk_cash_session_id', $session->id, now()->addMinutes(30));

        return back()->with('success', "Sesi {$session->session_code} aktif! Tombol Pembayaran Cash di Kiosk sekarang menyala.");
    }

    public function deactivate()
    {
        Cache::forget('kiosk_cash_session_id');

        return back()->with('success', 'Akses Pembayaran Cash di Kiosk dinonaktifkan.');
    }

    public function destroy(BoothSession $session)
    {
        if ($session->payment_status === 'paid') {
            return back()->withErrors(['session' => 'Sesi yang sudah terpakai tidak dapat dihapus.']);
        }

        if (Cache::get('kiosk_cash_session_id') === $session->id) {
            Cache::forget('kiosk_cash_session_id');
        }

        $session->delete();

        return back()->with('success', 'Sesi berhasil dihapus.');
    }
}
