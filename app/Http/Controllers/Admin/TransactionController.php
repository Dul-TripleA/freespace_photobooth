<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BoothSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TransactionController extends Controller
{
    public function index(Request $request)
    {
        $filters = [
            'search' => $request->input('search', ''),
            'method' => $request->input('method', 'all'),
            'status' => $request->input('status', 'all'),
            'start_date' => $request->input('start_date', now()->startOfMonth()->toDateString()),
            'end_date' => $request->input('end_date', now()->toDateString()),
        ];

        $query = $this->buildFilteredQuery($filters);

        // Statistik berdasarkan filter aktif
        $statsQuery = clone$query;
        $paidQuery = (clone$statsQuery)->where('payment_status', 'paid');

        $summary = [
            'total_sessions' => (clone $statsQuery)->count(),
            'paid_sessions' => (clone $paidQuery)->count(),
            'total_qris_revenue' => (int) (clone $paidQuery)
                ->whereIn('payment_method', ['online', 'online_pay'])
                ->sum('amount'),
            'cashless_count' => (clone $paidQuery)->where('payment_method', 'cashless')->count(),
            'voucher_count' => (clone $paidQuery)->where('payment_method', 'voucher')->count(),
            'online_count' => (clone $paidQuery)->whereIn('payment_method', ['online', 'online_pay'])->count(),
        ];

        // Top 3 Frame terpopuler pada rentang filter
        $topFrames = (clone$paidQuery)
            ->whereNotNull('frame_id')
            ->select('frame_id', DB::raw('COUNT(*) as total'))
            ->groupBy('frame_id')
            ->orderByDesc('total')
            ->with('frame:id,name')
            ->take(3)
            ->get()
            ->map(fn ($row) => [
                'name' => $row->frame?->name ?? 'Unknown Frame',
                'total' => $row->total,
            ]);

        // Tabel transaksi (paginated)
        $transactions =$query
            ->with(['frame:id,name'])
            ->latest()
            ->paginate(20)
            ->withQueryString()
            ->through(fn ($session) => [
                'id' => $session->id,
                'session_code' => $session->session_code,
                'invoice_number' => $session->invoice_number,
                'payment_method' => $session->payment_method,
                'payment_status' => $session->payment_status,
                'amount' => (int) $session->amount,
                'frame_name' => $session->frame?->name ?? '-',
                'gallery_url' => url('/gallery/' . ($session->gallery_token ?? $session->session_code)),
                'created_at' => $session->created_at->format('d M Y, H:i'),
                'paid_at' => $session->paid_at ? \Carbon\Carbon::parse($session->paid_at)->format('H:i') : '-',
            ]);

        return Inertia::render('Admin/Transactions/Index', [
            'transactions' => $transactions,
            'summary' => $summary,
            'topFrames' => $topFrames,
            'filters' => $filters,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = [
            'search' => $request->input('search', ''),
            'method' => $request->input('method', 'all'),
            'status' => $request->input('status', 'all'),
            'start_date' => $request->input('start_date', now()->startOfMonth()->toDateString()),
            'end_date' => $request->input('end_date', now()->toDateString()),
        ];

        $rows = $this->buildFilteredQuery($filters)
            ->with(['frame:id,name'])
            ->latest()
            ->get();

        $filename = 'laporan-selfbooth-' . $filters['start_date'] . '-sd-' .$filters['end_date'] . '.csv';

        return response()->streamDownload(function () use ($rows) {$handle = fopen('php://output', 'w');
            // UTF-8 BOM agar Excel langsung membaca format kolom dengan rapi
            fprintf($handle, chr(0xEF) . chr(0xBB) . chr(0xBF));

            fputcsv($handle, [
                'Tanggal & Waktu',
                'Kode Sesi',
                'No Invoice',
                'Metode Pembayaran',
                'Status',
                'Nominal (Rp)',
                'Frame',
                'Link Galeri',
            ]);

            foreach ($rows as$row) {
                fputcsv($handle, [$row->created_at->format('Y-m-d H:i:s'),
                    $row->session_code,$row->invoice_number ?? '-',
                    strtoupper($row->payment_method),
                    strtoupper($row->payment_status),$row->amount ?? 0,
                    $row->frame?->name ?? '-',
                    url('/gallery/' . ($row->gallery_token ?? $row->session_code)),
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function buildFilteredQuery(array $filters)
    {
        $query = BoothSession::query();

        if (!empty($filters['start_date'])) {
            $query->whereDate('created_at', '>=',$filters['start_date']);
        }

        if (!empty($filters['end_date'])) {
            $query->whereDate('created_at', '<=',$filters['end_date']);
        }

        if (!empty($filters['method']) &&$filters['method'] !== 'all') {
            if ($filters['method'] === 'online') {$query->whereIn('payment_method', ['online', 'online_pay']);
            } else {
                $query->where('payment_method',$filters['method']);
            }
        }

        if (!empty($filters['status']) &&$filters['status'] !== 'all') {
            $query->where('payment_status',$filters['status']);
        }

        if (!empty($filters['search'])) {$search = trim($filters['search']);$query->where(function ($q) use ($search) {
                $q->where('session_code', 'ilike', "\%{$search}%")
                  ->orWhere('invoice_number', 'ilike', "%{$search}%");
            });
        }

        return $query;
    }
}