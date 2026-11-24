<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTransactionAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->session()->get('admin_transaction_authenticated', false)) {
            $request->session()->put('admin_transaction_intended', $request->fullUrl());
            return redirect()->route('admin.transactions.unlock');
        }

        return $next($request);
    }
}