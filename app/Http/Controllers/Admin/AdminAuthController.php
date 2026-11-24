<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use App\Models\AccessCode;
use Illuminate\Support\Facades\Hash;

class AdminAuthController extends Controller
{
    // Form Kode Akses Admin Utama
    public function showLogin(Request $request)
    {
        if ($request->session()->get('admin_authenticated', false)) {
            return redirect()->route('admin.dashboard');
        }

        return Inertia::render('Admin/AccessLock', [
            'mode' => 'admin',
            'submitUrl' => route('admin.login.submit'),
            'backUrl' => '/',
            'backLabel' => '← Kembali ke Kiosk',
        ]);
    }

    public function login(Request $request)
    {
        $request->validate([
            'code' => 'required|string',
        ], [
            'code.required' => 'Masukkan kode akses terlebih dahulu.',
        ]);

        $record = AccessCode::where('key', 'admin')->first();

        if (!$record || !Hash::check(trim((string) $request->input('code')), $record->code_hash)) {
            return back()->withErrors([
                'code' => 'Kode akses Admin tidak valid.',
            ]);
        }

        $request->session()->regenerate();
        $request->session()->put('admin_authenticated', true);

        return redirect()->intended('/admin');
    }

    public function unlockTransaction(Request $request)
    {
        $request->validate([
            'code' => 'required|string',
        ], [
            'code.required' => 'Masukkan kode akses transaksi terlebih dahulu.',
        ]);

        $record = AccessCode::where('key', 'transaction')->first();

        if (!$record || !Hash::check(trim((string) $request->input('code')), $record->code_hash)) {
            return back()->withErrors([
                'code' => 'Kode akses Transaksi tidak valid.',
            ]);
        }

        $request->session()->put('admin_transaction_authenticated', true);

        $intended = $request->session()->pull('admin_transaction_intended', '/admin/transactions');
        return redirect($intended);
    }

    // Form Kode Khusus Menu Transaksi
    public function showTransactionUnlock(Request $request)
    {
        if ($request->session()->get('admin_transaction_authenticated', false)) {
            return redirect('/admin/transactions');
        }

        return Inertia::render('Admin/AccessLock', [
            'mode' => 'transaction',
            'submitUrl' => route('admin.transactions.unlock.submit'),
            'backUrl' => '/admin',
            'backLabel' => '← Kembali ke Control Center',
        ]);
    }


    // Kunci kembali menu transaksi saja
    public function lockTransaction(Request $request)
    {
        $request->session()->forget('admin_transaction_authenticated');
        return redirect('/admin');
    }

    // Keluar dari seluruh halaman Admin
    public function logout(Request $request)
    {
        $request->session()->forget([
            'admin_authenticated',
            'admin_transaction_authenticated',
            'admin_transaction_intended',
        ]);

        return redirect()->route('admin.login');
    }
}
