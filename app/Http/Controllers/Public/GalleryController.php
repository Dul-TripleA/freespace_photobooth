<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\BoothSession;
use App\Models\Frame;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;

class GalleryController extends Controller
{
    public function show(Request $request, $token = null)
    {
        $token = (string) ($token ?? $request->query('token'));

        $session = BoothSession::with(['frame', 'media'])
            ->where(function ($q) use ($token) {
                $q->where('gallery_token', $token)
                    ->orWhere('session_code', $token);

                if (Str::isUuid($token)) {
                    $q->orWhere('id', $token);
                }
            })
            ->firstOrFail();

        $formatUrl = function (?string $rawPath): string {
            if (!$rawPath) {
                return '';
            }

            if (
                str_starts_with($rawPath, 'http://') ||
                str_starts_with($rawPath, 'https://') ||
                str_starts_with($rawPath, '/')
            ) {
                return $rawPath;
            }

            return Storage::url($rawPath);
        };

        $formatMedia = function ($item, $index = null) use ($formatUrl) {
            if (!$item) {
                return null;
            }

            $data = $item->toArray();
            $rawPath = $data['file_path'] ?? $data['url'] ?? $data['path'] ?? '';

            return [
                'id' => $item->id,
                'type' => $data['type'] ?? '',
                'pose_number' => $data['pose_number'] ?? ($index !== null ? $index + 1 : null),
                'url' => $formatUrl($rawPath),
            ];
        };

        $media = $session->media ?? collect();

        $compositeItem = $media->first(fn ($m) => in_array($m->type, ['composite_photo', 'composite', 'strip'], true));
        $gifItem = $media->first(fn ($m) => in_array($m->type, ['gif', 'animation'], true));
        $rawItems = $media->filter(fn ($m) => in_array($m->type, ['raw_photo', 'raw', 'pose'], true))->sortBy('pose_number')->values();
        $liveItems = $media->filter(fn ($m) => in_array($m->type, ['pose_live', 'live_photo', 'video'], true))->sortBy('pose_number')->values();

        // Ambil semua foto hasil capture sesi dari manifest.json
        $manifestPath = "sessions/{$session->id}/shots/manifest.json";
        $manifestShots = Storage::disk('public')->exists($manifestPath)
            ? (json_decode(Storage::disk('public')->get($manifestPath), true) ?: [])
            : [];

        $allShots = collect($manifestShots)
            ->map(function ($shot, $idx) use ($formatUrl) {
                $photoSource = $shot['photo_url'] ?? $shot['photo_path'] ?? '';
                $liveSource = $shot['live_url'] ?? $shot['live_path'] ?? '';

                return [
                    'id' => $shot['id'] ?? "shot-{$idx}",
                    'photo_url' => $formatUrl($photoSource),
                    'live_url' => $liveSource ? $formatUrl($liveSource) : null,
                ];
            })
            ->filter(fn ($shot) => !empty($shot['photo_url']))
            ->values();

        // Fallback jika relasi frame belum ter-hydrate
        $frame = $session->frame ?? ($session->frame_id ? Frame::find($session->frame_id) : null);

        $slotsConfig = [];
        if ($frame && $frame->slots_config) {
            $slotsConfig = is_string($frame->slots_config)
                ? (json_decode($frame->slots_config, true) ?: [])
                : $frame->slots_config;
        }

        return Inertia::render('Gallery', [
            'session' => [
                'id' => $session->id,
                'session_code' => $session->session_code,
                'selected_filter' => $session->selected_filter ?? 'normal',
                'created_at' => $session->created_at,
            ],
            'frame' => $frame ? [
                'id' => $frame->id,
                'name' => $frame->name,
                'overlay_path' => $formatUrl($frame->overlay_path),
                'canvas_width' => (int) ($frame->canvas_width ?: 1200),
                'canvas_height' => (int) ($frame->canvas_height ?: 1800),
                'slots_config' => array_values($slotsConfig),
            ] : null,
            'compositePhoto' => $formatMedia($compositeItem),
            'gifMedia' => $formatMedia($gifItem),
            'rawPhotos' => $rawItems->map(fn ($item, $idx) => $formatMedia($item, $idx))->values(),
            'livePhotos' => $liveItems->map(fn ($item, $idx) => $formatMedia($item, $idx))->values(),
            'allShots' => $allShots,
        ]);
    }
}