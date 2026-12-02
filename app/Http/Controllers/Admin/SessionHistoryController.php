<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BoothSession;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SessionHistoryController extends Controller
{
    public function index(Request $request)
    {
        $search = trim((string)$request->input('search', ''));

        $sessions = BoothSession::with(['frame', 'media'])
            ->where('payment_status', 'paid')
            ->when($search !== '', function ($q) use ($search) {
                $q->where('session_code', 'like', "\%{$search}%");
            })
            ->latest()
            ->take(40)
            ->get()
            ->map(function ($s) {
                $composite =$s->media->firstWhere('type', 'composite_photo');
                $tokenValue =$s->gallery_token ?? $s->session_code ?? $s->id;

                return [
                    'id' => $s->id,
                    'session_code' => $s->session_code,
                    'payment_method' => $s->payment_method,
                    'frame_name' => $s->frame?->name ?? '-',
                    'composite_photo' => $composite?->file_path,
                    'gallery_url' => url('/gallery/' . $tokenValue),
                    'created_at' => $s->created_at->format('d M Y, H:i'),
                ];
            });

        return Inertia::render('Admin/SessionHistory/Index', [
            'sessions' => $sessions,
            'filters' => [
                'search' => $search,
            ],
        ]);
    }
}