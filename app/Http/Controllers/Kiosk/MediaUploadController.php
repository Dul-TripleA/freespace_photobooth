<?php

namespace App\Http\Controllers\Kiosk;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateSessionGif;
use App\Models\BoothSession;
use App\Models\SessionMedia;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class MediaUploadController extends Controller
{
    /**
     * 1. Simpan 1 jepretan (foto + live photo) di latar belakang saat sesi Capture.
     *    Dipanggil setiap kali pengunjung menekan tombol jepret selama batas 5 menit.
     */
    public function storeShot(Request $request, BoothSession $session)
    {
        // Tolak jika sesi foto sudah dikunci (sudah masuk tahap Pilih Foto)
        if ($session->capture_completed_at) {
            return response()->json([
                'message' => 'Sesi foto sudah selesai dan dikunci.',
            ], 403);
        }

        $request->validate([
            'photo' => 'required|string',
            'live_photo' => 'nullable|file|max:25600',
        ]);

        $shotsDir = "sessions/{$session->id}/shots";
        $shotId = uniqid('shot_');

        // A. Simpan foto mentah JPEG
        $photoPath = "{$shotsDir}/{$shotId}.jpg";
        $this->saveBase64Image($request->input('photo'), $photoPath);

        // B. Simpan video Live Photo jika ada
        $livePath = null;
        if ($request->hasFile('live_photo')) {
            $videoFile = $request->file('live_photo');
            $ext = $videoFile->getClientOriginalExtension() ?: 'webm';
            $livePath = $videoFile->storeAs($shotsDir, "{$shotId}.{$ext}", 'public');
        }

        // C. Catat ke manifest.json agar bisa dibaca halaman Select.vue
        $manifestPath = "{$shotsDir}/manifest.json";
        $shots = Storage::disk('public')->exists($manifestPath)
            ? json_decode(Storage::disk('public')->get($manifestPath), true) ?? []
            : [];

        $shotItem = [
            'id' => $shotId,
            'photo_path' => $photoPath,
            'photo_url' => Storage::url($photoPath),
            'live_path' => $livePath,
            'live_url' => $livePath ? Storage::url($livePath) : null,
        ];

        $shots[] = $shotItem;
        Storage::disk('public')->put($manifestPath, json_encode($shots));

        return response()->json(['shot' => $shotItem]);
    }

    /**
     * 2. Simpan hasil akhir dari halaman Select.vue:
     *    - Update frame_id (jika pengunjung ganti frame) & selected_filter
     *    - Simpan composite.jpg
     *    - Salin foto mentah & Live Photo sesuai pose yang dipilih pengunjung
     *    - Generate GIF di latar belakang & arahkan ke Result
     */
    public function upload(Request $request, BoothSession $session)
    {
        $request->validate([
            'frame_id' => 'nullable|exists:frames,id',
            'composite_image' => 'required|string',
            'selected_shot_ids' => 'required|array|min:1',
            'selected_shot_ids.*' => 'required|string',
            'filter' => 'nullable|string',
        ]);

        // Update frame (jika diganti di halaman Select), filter, dan pastikan sesi terkunci
        $updateData = [
            'selected_filter' => $request->input('filter', 'normal'),
            'capture_completed_at' => $session->capture_completed_at ?? now(),
        ];

        if ($request->filled('frame_id')) {
            $updateData['frame_id'] = $request->input('frame_id');
        }

        $session->update($updateData);

        $sessionFolder = "sessions/{$session->id}";

        // Hapus record media lama jika ada (mencegah duplikasi jika tombol terklik ganda)
        SessionMedia::where('booth_session_id', $session->id)
            ->whereIn('type', ['composite_photo', 'raw_photo', 'pose_live'])
            ->delete();

        // A. Simpan Foto Komposit Akhir (sudah tergabung dengan frame & filter)
        $compositePath = "{$sessionFolder}/composite.jpg";
        $this->saveBase64Image($request->input('composite_image'), $compositePath);

        SessionMedia::create([
            'booth_session_id' => $session->id,
            'type' => 'composite_photo',
            'file_path' => '/storage/' . $compositePath,
        ]);

        // B. Baca daftar jepretan dari manifest.json dan petakan berdasarkan ID
        $manifestPath = "{$sessionFolder}/shots/manifest.json";
        $manifestShots = Storage::disk('public')->exists($manifestPath)
            ? json_decode(Storage::disk('public')->get($manifestPath), true) ?? []
            : [];

        $shotsById = collect($manifestShots)->keyBy('id');

        // C. Salin foto mentah & video Live Photo sesuai urutan pose yang dipilih
        foreach ($request->input('selected_shot_ids') as $index => $shotId) {
            $shot = $shotsById->get($shotId);
            if (!$shot) {
                continue;
            }

            $poseNum = $index + 1;

            // 1) Foto statis (raw_photo) per pose
            if (!empty($shot['photo_path']) && Storage::disk('public')->exists($shot['photo_path'])) {
                $rawPath = "{$sessionFolder}/raw_pose_{$poseNum}.jpg";
                Storage::disk('public')->copy($shot['photo_path'], $rawPath);

                SessionMedia::create([
                    'booth_session_id' => $session->id,
                    'type' => 'raw_photo',
                    'pose_number' => $poseNum,
                    'file_path' => '/storage/' . $rawPath,
                ]);
            }

            // 2) Video Live Photo (pose_live) per pose
            if (!empty($shot['live_path']) && Storage::disk('public')->exists($shot['live_path'])) {
                $ext = pathinfo($shot['live_path'], PATHINFO_EXTENSION) ?: 'webm';
                $liveDestPath = "{$sessionFolder}/live_pose_{$poseNum}.{$ext}";
                Storage::disk('public')->copy($shot['live_path'], $liveDestPath);

                SessionMedia::create([
                    'booth_session_id' => $session->id,
                    'type' => 'pose_live',
                    'pose_number' => $poseNum,
                    'file_path' => '/storage/' . $liveDestPath,
                ]);
            }
        }

        // D. Picu pembuatan GIF di latar belakang berdasarkan pose yang terpilih
        GenerateSessionGif::dispatchAfterResponse($session);

        // E. Arahkan ke halaman Hasil (QR Code & Auto Print)
        return redirect()->route('kiosk.result', ['session' => $session->id]);
    }

    // Helper untuk mengubah string Base64 dari Vue menjadi file fisik
    private function saveBase64Image(string $base64String, string $path): void
    {
        $fileData = preg_replace('/^data:image\/\w+;base64,/', '', $base64String);
        Storage::disk('public')->put($path, base64_decode($fileData));
    }
}