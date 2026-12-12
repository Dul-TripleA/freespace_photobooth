<script setup>
import { Head, router } from "@inertiajs/vue3";
import { ref, computed, nextTick, onMounted, onBeforeUnmount } from "vue";
import axios from "axios";

const props = defineProps({
    session: Object,
    frame: Object,
    initialShots: {
        type: Array,
        default: () => [],
    },
});

// Konfigurasi Local Camera & Print Bridge di macOS
const BRIDGE_URL = "http://127.0.0.1:9200";
const MAX_UPLOAD_WIDTH = 2000;

// Referensi DOM
const videoRef = ref(null);
const galleryScrollRef = ref(null);

// State Kamera & Bridge
const stream = ref(null);
const isCameraReady = ref(false);
const cameraError = ref("");
const isCheckingCamera = ref(false);
const isMirrored = ref(true);
const isBridgeOnline = ref(false);
const isCheckingBridge = ref(false);
const captureStatusText = ref("");
const captureError = ref("");

// State Pemotretan Bebas (Unlimited selama 5 Menit)
// Muat foto yang sudah tersimpan di server jika halaman sempat ter-refresh
const capturedShots = ref(
    (props.initialShots || []).map((shot) => ({
        tempId: shot.id,
        previewUrl: shot.photo_url,
        dataUrl: null,
        liveFile: null,
        uploading: false,
        uploaded: true,
        failed: false,
    })),
); // [{ tempId, previewUrl, dataUrl, liveFile, uploading, uploaded, failed }]
const countdown = ref(0);
const isCapturing = ref(false);
const showFlash = ref(false);
const isFinishing = ref(false);
const recommendedPoses = computed(
    () => props.frame?.total_poses || props.frame?.pose_count || 3,
);

// Antrean upload di latar belakang
const pendingUploads = new Set();

const uploadedCount = computed(
    () => capturedShots.value.filter((s) => s.uploaded).length,
);
const uploadingCount = computed(
    () => capturedShots.value.filter((s) => s.uploading).length,
);

// State Timer Maksimal 5 Menit (Persisten per Session ID)
const MAX_CAPTURE_SECONDS = 5 * 60;
const remainingSeconds = ref(MAX_CAPTURE_SECONDS);
const isSessionTimedOut = ref(false);
let sessionTimerInterval = null;

const deadlineStorageKey = computed(
    () => `capture_deadline_${props.session?.id}`,
);

const formattedTimeLeft = computed(() => {
    const mins = Math.floor(remainingSeconds.value / 60);
    const secs = remainingSeconds.value % 60;
    return `${String(mins).padStart(2, "0")}:${String(secs).padStart(2, "0")}`;
});

// Variabel Perekaman Live Photo (WebM/MP4)
let mediaRecorder = null;
let recordedChunks = [];

const toggleMirror = () => {
    if (!isCameraReady.value || isCapturing.value || isFinishing.value) return;
    isMirrored.value = !isMirrored.value;
};

// 0. Cek Status Local Camera Bridge (gphoto2)
const checkBridgeHealth = async () => {
    isCheckingBridge.value = true;
    try {
        const res = await fetch(`${BRIDGE_URL}/health`, {
            method: "GET",
            signal: AbortSignal.timeout(1500),
        });
        if (!res.ok) {
            isBridgeOnline.value = false;
            return false;
        }
        const data = await res.json();
        isBridgeOnline.value = Boolean(data?.ok);
        return isBridgeOnline.value;
    } catch {
        isBridgeOnline.value = false;
        return false;
    } finally {
        isCheckingBridge.value = false;
    }
};

// 1. Inisialisasi Kamera (Prioritas USB Capture Card untuk Live View)
const initCamera = async () => {
    stopCamera();
    isCheckingCamera.value = true;
    isCameraReady.value = false;
    cameraError.value = "";

    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        cameraError.value =
            "Browser tidak mendukung akses kamera atau halaman tidak dibuka lewat HTTPS / localhost.";
        isCheckingCamera.value = false;
        return;
    }

    try {
        let captureCard = null;
        try {
            const devices = await navigator.mediaDevices.enumerateDevices();
            const videoInputs = devices.filter((d) => d.kind === "videoinput");
            captureCard = videoInputs.find((d) =>
                /usb|capture|hdmi|cam link|video/i.test(d.label),
            );
        } catch (e) { }

        const primaryConstraints = captureCard
            ? {
                deviceId: { exact: captureCard.deviceId },
                width: { ideal: 1280 },
                height: { ideal: 720 },
            }
            : {
                width: { ideal: 1280 },
                height: { ideal: 720 },
            };

        try {
            stream.value = await navigator.mediaDevices.getUserMedia({
                video: primaryConstraints,
                audio: false,
            });
        } catch (constraintErr) {
            if (
                constraintErr.name === "OverconstrainedError" ||
                constraintErr.name === "ConstraintNotSatisfiedError"
            ) {
                stream.value = await navigator.mediaDevices.getUserMedia({
                    video: true,
                    audio: false,
                });
            } else {
                throw constraintErr;
            }
        }

        if (videoRef.value) {
            videoRef.value.srcObject = stream.value;
            await videoRef.value.play().catch(() => { });
        }

        isCameraReady.value = true;
    } catch (error) {
        console.error("Gagal inisialisasi kamera:", error);

        if (
            error.name === "NotFoundError" ||
            error.name === "DevicesNotFoundError"
        ) {
            cameraError.value =
                "Input kamera tidak terdeteksi. Pastikan kabel kamera/capture card terpasang dan menyala.";
        } else if (
            error.name === "NotAllowedError" ||
            error.name === "PermissionDeniedError"
        ) {
            cameraError.value =
                "Akses kamera ditolak oleh Chrome. Izinkan kamera lewat ikon pengaturan di sebelah URL.";
        } else if (
            error.name === "NotReadableError" ||
            error.name === "TrackStartError"
        ) {
            cameraError.value =
                "Kamera sedang digunakan oleh aplikasi lain (misal EOS Utility / Zoom / tab lain).";
        } else {
            cameraError.value = `Gagal mengakses kamera (${error.name || "Unknown Error"}).`;
        }
    } finally {
        isCheckingCamera.value = false;
    }
};

const stopCamera = () => {
    if (mediaRecorder && mediaRecorder.state !== "inactive") {
        try {
            mediaRecorder.stop();
        } catch (e) { }
    }
    if (stream.value) {
        stream.value.getTracks().forEach((track) => track.stop());
        stream.value = null;
    }
};

// 2. Timer Maksimal 5 Menit
const startFiveMinuteTimer = () => {
    if (!props.session?.id) return;

    let deadline = Number(sessionStorage.getItem(deadlineStorageKey.value));
    if (!deadline || Number.isNaN(deadline)) {
        deadline = Date.now() + MAX_CAPTURE_SECONDS * 1000;
        sessionStorage.setItem(deadlineStorageKey.value, String(deadline));
    }

    const tick = () => {
        const left = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
        remainingSeconds.value = left;

        if (left <= 0) {
            clearInterval(sessionTimerInterval);
            sessionTimerInterval = null;
            handleSessionTimeout();
        }
    };

    tick();
    sessionTimerInterval = setInterval(tick, 1000);
};

const handleSessionTimeout = () => {
    if (isSessionTimedOut.value || isFinishing.value) return;
    isSessionTimedOut.value = true;
    sessionStorage.removeItem(deadlineStorageKey.value);

    // Jika minimal ada 1 foto terambil, otomatis lanjut ke Pilih Foto
    if (capturedShots.value.length > 0) {
        finishAndSelectPhotos();
        return;
    }

    // Jika belum foto sama sekali, kembali ke halaman awal
    stopCamera();
    router.visit("/");
};

// 3. Perekaman Live Photo (WebM) - Crop Cover 4:3 agar tidak ada garis hitam di Motion Preview
const LIVE_TARGET_WIDTH = 960;
const LIVE_TARGET_HEIGHT = 720; // Rasio 4:3 (1.333)
let liveCanvas = null;
let liveCtx = null;
let liveRenderFrameId = null;

const getSupportedMimeType = () => {
    const types = [
        "video/webm;codecs=vp9",
        "video/webm;codecs=vp8",
        "video/webm",
        "video/mp4",
    ];
    return types.find((t) => MediaRecorder.isTypeSupported(t)) || "";
};

const stopLiveCanvasLoop = () => {
    if (liveRenderFrameId !== null) {
        cancelAnimationFrame(liveRenderFrameId);
        liveRenderFrameId = null;
    }
};

const drawCroppedLiveFrame = () => {
    const video = videoRef.value;
    if (
        liveCtx &&
        liveCanvas &&
        video &&
        video.readyState >= 2 &&
        video.videoWidth > 0 &&
        video.videoHeight > 0
    ) {
        const srcW = video.videoWidth;
        const srcH = video.videoHeight;
        const srcRatio = srcW / srcH;
        const dstRatio = LIVE_TARGET_WIDTH / LIVE_TARGET_HEIGHT;

        let sx = 0;
        let sy = 0;
        let sw = srcW;
        let sh = srcH;

        // Crop sisi kiri/kanan jika video lebih lebar dari slot (misal 16:9 ke 4:3)
        if (srcRatio > dstRatio) {
            sw = Math.round(srcH * dstRatio);
            sx = Math.round((srcW - sw) / 2);
        } else if (srcRatio < dstRatio) {
            sh = Math.round(srcW / dstRatio);
            sy = Math.round((srcH - sh) / 2);
        }

        liveCtx.save();
        liveCtx.clearRect(0, 0, LIVE_TARGET_WIDTH, LIVE_TARGET_HEIGHT);
        if (isMirrored.value) {
            liveCtx.translate(LIVE_TARGET_WIDTH, 0);
            liveCtx.scale(-1, 1);
        }
        liveCtx.drawImage(
            video,
            sx,
            sy,
            sw,
            sh,
            0,
            0,
            LIVE_TARGET_WIDTH,
            LIVE_TARGET_HEIGHT,
        );
        liveCtx.restore();
    }

    if (mediaRecorder && mediaRecorder.state === "recording") {
        liveRenderFrameId = requestAnimationFrame(drawCroppedLiveFrame);
    }
};

const startLivePhotoRecording = (_mediaStream) => {
    if (!videoRef.value || typeof MediaRecorder === "undefined") return;
    stopLiveCanvasLoop();
    recordedChunks = [];

    try {
        liveCanvas = document.createElement("canvas");
        liveCanvas.width = LIVE_TARGET_WIDTH;
        liveCanvas.height = LIVE_TARGET_HEIGHT;
        liveCtx = liveCanvas.getContext("2d");

        const canvasStream = liveCanvas.captureStream(24);
        const mimeType = getSupportedMimeType();
        mediaRecorder = mimeType
            ? new MediaRecorder(canvasStream, { mimeType })
            : new MediaRecorder(canvasStream);

        mediaRecorder.ondataavailable = (event) => {
            if (event.data && event.data.size > 0) {
                recordedChunks.push(event.data);
            }
        };

        mediaRecorder.start(100);
        liveRenderFrameId = requestAnimationFrame(drawCroppedLiveFrame);
    } catch (err) {
        console.warn("Gagal memulai rekaman Live Photo:", err);
        stopLiveCanvasLoop();
    }
};

const stopLivePhotoRecording = (shotNumber) => {
    return new Promise((resolve) => {
        stopLiveCanvasLoop();

        if (!mediaRecorder || mediaRecorder.state === "inactive") {
            resolve(null);
            return;
        }

        mediaRecorder.onstop = () => {
            const mimeType = mediaRecorder.mimeType || "video/webm";
            const blob = new Blob(recordedChunks, { type: mimeType });
            const ext = mimeType.includes("mp4") ? "mp4" : "webm";
            const file = new File([blob], `live_shot_${shotNumber}.${ext}`, {
                type: mimeType,
            });
            mediaRecorder = null;
            recordedChunks = [];
            resolve(file);
        };

        mediaRecorder.stop();
    });
};

// 4A. Ambil Frame Foto dari Video (Fallback jika Bridge tidak aktif)
// const snapPhotoDataUrl = () => {
//     const video = videoRef.value;
//     if (!video || !video.videoWidth) return null;

//     const offscreenCanvas = document.createElement("canvas");
//     offscreenCanvas.width = video.videoWidth;
//     offscreenCanvas.height = video.videoHeight;
//     const ctx = offscreenCanvas.getContext("2d");

//     if (isMirrored.value) {
//         ctx.translate(offscreenCanvas.width, 0);
//         ctx.scale(-1, 1);
//     }
//     ctx.drawImage(video, 0, 0);

//     return offscreenCanvas.toDataURL("image/jpeg", 0.92);
// };

// 4B. Optimalkan & Sinkronkan Mirror Foto Hasil DSLR dari Bridge
const processBridgePhoto = (rawDataUrl) => {
    return new Promise((resolve, reject) => {
        const img = new Image();
        img.onload = () => {
            const scale =
                img.width > MAX_UPLOAD_WIDTH
                    ? MAX_UPLOAD_WIDTH / img.width
                    : 1;
            const targetWidth = Math.round(img.width * scale);
            const targetHeight = Math.round(img.height * scale);

            const canvas = document.createElement("canvas");
            canvas.width = targetWidth;
            canvas.height = targetHeight;
            const ctx = canvas.getContext("2d");

            if (isMirrored.value) {
                ctx.translate(targetWidth, 0);
                ctx.scale(-1, 1);
            }
            ctx.drawImage(img, 0, 0, targetWidth, targetHeight);

            resolve(canvas.toDataURL("image/jpeg", 0.92));
        };
        img.onerror = () => reject(new Error("Gagal memproses gambar DSLR"));
        img.src = rawDataUrl;
    });
};

// 4C. Picu Shutter & Flash Fisik Canon via Local Camera Bridge
const captureFromBridge = async () => {
    const res = await fetch(`${BRIDGE_URL}/capture`, {
        method: "POST",
        signal: AbortSignal.timeout(15000),
    });

    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data?.ok || !data?.dataUrl) {
        throw new Error(data?.error || `Bridge HTTP ${res.status}`);
    }

    return processBridgePhoto(data.dataUrl);
};

// 5. Upload 1 Jepretan di Latar Belakang ke MediaUploadController::storeShot
const uploadShotInBackground = (shotEntry) => {
    shotEntry.uploading = true;
    shotEntry.failed = false;

    const formData = new FormData();
    formData.append("photo", shotEntry.dataUrl);
    if (shotEntry.liveFile) {
        formData.append("live_photo", shotEntry.liveFile);
    }

    const req = axios
        .post(`/kiosk/session/${props.session.id}/shot`, formData)
        .then(() => {
            shotEntry.uploading = false;
            shotEntry.uploaded = true;
            shotEntry.failed = false;
            shotEntry.liveFile = null;
        })
        .catch((err) => {
            console.error("Gagal unggah foto:", err.response?.data || err);
            shotEntry.uploading = false;
            shotEntry.uploaded = false;
            shotEntry.failed = true;
        })
        .finally(() => {
            pendingUploads.delete(req);
        });

    pendingUploads.add(req);
    return req;
};

// 6. Jepret 1 Foto (100% dari Kamera Canon via Local Bridge, Tanpa Fallback Capture Card)
const takeSingleShot = async () => {
    if (
        !isCameraReady.value ||
        isCapturing.value ||
        isFinishing.value ||
        isSessionTimedOut.value
    ) {
        return;
    }

    captureError.value = "";

    // Cek ulang koneksi Bridge otomatis sebelum countdown dimulai
    if (!isBridgeOnline.value) {
        const online = await checkBridgeHealth();
        if (!online) {
            captureError.value =
                "Local Bridge tidak aktif (127.0.0.1:9200). Pastikan bridge.mjs berjalan di Mac.";
            return;
        }
    }

    isCapturing.value = true;
    captureStatusText.value = "BERSIAP...";

    try {
        for (let sec = 3; sec > 0; sec--) {
            if (isSessionTimedOut.value) return;
            countdown.value = sec;

            if (sec === 2 && stream.value) {
                startLivePhotoRecording(stream.value);
            }

            await new Promise((r) => setTimeout(r, 1000));
        }

        countdown.value = 0;
        if (isSessionTimedOut.value) return;

        const shotNumber = capturedShots.value.length + 1;

        // Hentikan Live Photo sebelum shutter fisik agar kedip hitam HDMI tidak terekam
        const liveFile = await stopLivePhotoRecording(shotNumber);

        captureStatusText.value = "MEMICU SHUTTER & FLASH...";
        showFlash.value = true;
        setTimeout(() => (showFlash.value = false), 180);

        let dataUrl = null;
        try {
            dataUrl = await captureFromBridge();
        } catch (bridgeErr) {
            console.error("Gagal ambil foto dari kamera DSLR:", bridgeErr);
            captureError.value = `Kamera gagal memotret: ${bridgeErr.message || "Cek kabel USB / fokus / SD card kamera."}`;
            return;
        }

        if (dataUrl) {
            capturedShots.value.push({
                tempId: Date.now() + Math.random(),
                previewUrl: dataUrl,
                dataUrl,
                liveFile,
                uploading: true,
                uploaded: false,
                failed: false,
            });

            const entry =
                capturedShots.value[capturedShots.value.length - 1];
            uploadShotInBackground(entry);

            await nextTick();
            if (galleryScrollRef.value) {
                galleryScrollRef.value.scrollTo({
                    top: galleryScrollRef.value.scrollHeight,
                    behavior: "smooth",
                });
            }
        }
    } finally {
        countdown.value = 0;
        captureStatusText.value = "";
        isCapturing.value = false;
    }
};

// 7. Selesai Capture -> Tunggu Upload -> Kunci Sesi & Pindah ke Halaman Pilih Foto
const finishAndSelectPhotos = async () => {
    if (isFinishing.value || capturedShots.value.length === 0) return;

    isFinishing.value = true;
    if (sessionTimerInterval) {
        clearInterval(sessionTimerInterval);
        sessionTimerInterval = null;
    }

    const failedShots = capturedShots.value.filter((s) => s.failed);
    if (failedShots.length > 0) {
        await Promise.all(failedShots.map((s) => uploadShotInBackground(s)));
    }

    if (pendingUploads.size > 0) {
        await Promise.all(Array.from(pendingUploads));
    }

    if (uploadedCount.value === 0) {
        isFinishing.value = false;
        alert("Foto gagal diunggah ke server. Cek Console / Network tab.");
        return;
    }

    sessionStorage.removeItem(deadlineStorageKey.value);
    stopCamera();

    router.post(`/kiosk/session/${props.session.id}/finish-capture`);
};

// Dukungan Remote Shutter Bluetooth (Spasi / Enter)
const handleKeydown = (e) => {
    if (e.code === "Space" || e.code === "Enter") {
        e.preventDefault();
        takeSingleShot();
    }
};

onMounted(async () => {
    window.addEventListener("keydown", handleKeydown);
    startFiveMinuteTimer();
    await Promise.all([initCamera(), checkBridgeHealth()]);
});

onBeforeUnmount(() => {
    window.removeEventListener("keydown", handleKeydown);
    if (sessionTimerInterval) clearInterval(sessionTimerInterval);
    stopCamera();
});
</script>

<template>

    <Head title="Sesi Foto - SelfBooth" />

    <div class="fixed inset-0 h-screen w-screen overflow-hidden bg-[#080808] font-sans text-white select-none">
        <!-- Ambient editorial background -->
        <div class="pointer-events-none absolute inset-0 z-0 opacity-[0.045]">
            <div class="absolute inset-0" style="
                    background-image:
                        linear-gradient(to right, #ffffff 1px, transparent 1px),
                        linear-gradient(to bottom, #ffffff 1px, transparent 1px);
                    background-size: 110px 110px;
                "></div>
        </div>
        <div
            class="pointer-events-none absolute inset-0 z-0 bg-[radial-gradient(ellipse_at_50%_45%,transparent_0%,#080808_82%)]">
        </div>

        <!-- HEADER -->
        <header
            class="relative z-10 flex h-[68px] shrink-0 items-center justify-between border-b border-neutral-800 px-4 sm:px-6 lg:px-8">
            <div class="flex min-w-0 items-center gap-3 sm:gap-4">
                <div class="flex shrink-0 items-center gap-1.5" aria-hidden="true">
                    <span class="h-2.5 w-2.5 rounded-full bg-white"></span>
                    <span class="h-2.5 w-2.5 rounded-full bg-white"></span>
                    <span class="h-2.5 w-2.5 rounded-full bg-white"></span>
                </div>
                <div class="min-w-0 border-l border-neutral-700 pl-3 sm:pl-4">
                    <p
                        class="font-mono text-[9px] leading-none tracking-[0.18em] text-neutral-500 italic sm:text-[10px]">
                        Procold Studio
                    </p>
                    <h1
                        class="mt-1 truncate text-sm leading-none font-medium tracking-[0.16em] text-white sm:text-base">
                        SELFBOOTH
                    </h1>
                </div>

                <!-- Badge Multi-Sesi -->
                <div v-if="(session?.max_sessions || 1) > 1"
                    class="hidden border border-emerald-500/40 bg-emerald-500/10 px-2.5 py-1 font-mono text-[9px] font-bold tracking-[0.16em] text-emerald-300 md:block">
                    SESI {{ session.session_number || 1 }} /
                    {{ session.max_sessions }}
                </div>
            </div>

            <div class="flex shrink-0 items-center gap-2 sm:gap-3 lg:gap-4">
                <!-- Timer 5 Menit -->
                <div class="flex items-center gap-1.5 border px-2.5 py-1.5 font-mono text-xs font-bold tabular-nums tracking-widest sm:gap-2 sm:px-3"
                    :class="remainingSeconds <= 30
                        ? 'animate-pulse border-red-500 bg-red-500/20 text-red-400'
                        : remainingSeconds <= 60
                            ? 'border-amber-400/70 bg-amber-500/10 text-amber-300'
                            : 'border-neutral-700 bg-neutral-900 text-white'
                        " title="Sisa waktu sesi pengambilan foto">
                    <span class="hidden text-[9px] font-normal tracking-[0.14em] text-neutral-400 sm:inline">
                        WAKTU
                    </span>
                    <span>{{ formattedTimeLeft }}</span>
                </div>

                <div class="hidden text-right lg:block">
                    <p class="font-mono text-[9px] tracking-[0.18em] text-neutral-500">
                        FRAME AWAL
                    </p>
                    <p class="mt-1 max-w-40 truncate text-xs tracking-wide text-neutral-200">
                        {{ frame?.name || "-" }}
                    </p>
                </div>

                <!-- Counter Total Foto Terambil -->
                <div class="flex items-center gap-2 border border-neutral-700 px-2.5 py-1.5 sm:px-3">
                    <span
                        class="hidden font-mono text-[9px] tracking-[0.15em] text-neutral-500 sm:inline sm:text-[10px]">
                        FOTO
                    </span>
                    <span class="font-mono text-xs font-medium tabular-nums text-white sm:text-sm">
                        {{ String(capturedShots.length).padStart(2, "0") }}
                    </span>
                </div>
            </div>
        </header>

        <!-- MAIN WORKSPACE -->
        <main
            class="relative z-10 mx-auto grid h-[calc(100vh-68px)] w-full max-w-[1800px] grid-rows-[minmax(0,1.12fr)_minmax(0,0.88fr)] gap-3 p-3 sm:gap-4 sm:p-4 lg:grid-cols-[minmax(0,1.55fr)_minmax(340px,0.85fr)] lg:grid-rows-1 lg:px-6 lg:py-5 xl:px-8">
            <!-- 01. LIVE CAMERA -->
            <section @click="toggleMirror" :class="[
                'group relative min-h-0 overflow-hidden border border-neutral-700 bg-black',
                isCameraReady && !isCapturing && !isFinishing
                    ? 'cursor-pointer'
                    : '',
            ]" aria-label="Live camera preview">
                <video ref="videoRef" autoplay playsinline :style="{
                    transform: isMirrored ? 'scaleX(-1)' : 'scaleX(1)',
                }" class="h-full w-full object-cover"></video>

                <!-- Shutter Flash -->
                <div v-if="showFlash" class="pointer-events-none absolute inset-0 z-40 bg-white/90"></div>

                <!-- Overlays -->
                <div
                    class="pointer-events-none absolute inset-0 bg-gradient-to-b from-black/65 via-transparent to-black/75">
                </div>
                <div class="pointer-events-none absolute inset-0 border-[10px] border-transparent sm:border-[14px]">
                    <div class="absolute top-0 left-0 h-5 w-5 border-t border-l border-white/45 sm:h-7 sm:w-7"></div>
                    <div class="absolute top-0 right-0 h-5 w-5 border-t border-r border-white/45 sm:h-7 sm:w-7"></div>
                    <div class="absolute bottom-0 left-0 h-5 w-5 border-b border-l border-white/45 sm:h-7 sm:w-7"></div>
                    <div class="absolute right-0 bottom-0 h-5 w-5 border-r border-b border-white/45 sm:h-7 sm:w-7">
                    </div>
                </div>

                <!-- Top Bar -->
                <div
                    class="pointer-events-none absolute top-3 right-3 left-3 z-20 flex items-start justify-between gap-3 sm:top-5 sm:right-5 sm:left-5">
                    <div>
                        <p class="font-mono text-[9px] tracking-[0.2em] text-white/70 sm:text-[10px]">
                            01 / LIVE VIEW
                        </p>
                        <p class="mt-1 text-[10px] font-medium tracking-[0.12em] text-white sm:text-xs">
                            BEBAS FOTO SELAMA 5 MENIT • PILIH POSE DI HALAMAN
                            BERIKUTNYA
                        </p>
                    </div>

                    <div class="flex items-center gap-1.5 sm:gap-2">
                        <!-- Status Local Bridge DSLR + Flash -->
                        <button type="button" @click.stop="checkBridgeHealth"
                            :disabled="isCheckingBridge || isCapturing"
                            title="Klik untuk cek ulang koneksi Local Bridge DSLR"
                            class="pointer-events-auto border px-2 py-1 font-mono text-[8px] tracking-[0.16em] backdrop-blur-sm transition-colors sm:text-[9px]"
                            :class="isBridgeOnline
                                ? 'border-emerald-400/60 bg-emerald-500/20 text-emerald-300'
                                : 'border-white/25 bg-black/45 text-neutral-300 hover:border-white/50'
                                ">
                            {{
                                isCheckingBridge
                                    ? "CEK BRIDGE..."
                                    : isBridgeOnline
                                        ? "DSLR + FLASH"
                                        : "BRIDGE OFFLINE"
                            }}
                        </button>

                        <span v-if="isCameraReady && !cameraError"
                            class="border px-2 py-1 font-mono text-[8px] tracking-[0.16em] backdrop-blur-sm sm:text-[9px]"
                            :class="isMirrored
                                ? 'border-white/35 bg-black/45 text-white/85'
                                : 'border-amber-400/60 bg-amber-500/20 text-amber-300'
                                ">
                            {{ isMirrored ? "MIRROR" : "NON-MIRROR" }}
                        </span>

                        <span
                            class="border border-white/35 bg-black/45 px-2 py-1 font-mono text-[8px] tracking-[0.16em] text-white/85 backdrop-blur-sm sm:text-[9px]">
                            {{
                                cameraError
                                    ? "NO CAMERA"
                                    : isCheckingCamera
                                        ? "CONNECTING..."
                                        : isCapturing
                                            ? "CAPTURING"
                                            : "READY"
                            }}
                        </span>
                    </div>
                </div>

                <!-- Countdown Overlay -->
                <transition name="scale-fade">
                    <div v-if="countdown > 0"
                        class="absolute inset-0 z-30 flex flex-col items-center justify-center bg-black/55 backdrop-blur-[2px]">
                        <span class="mb-2 font-mono text-[9px] tracking-[0.28em] text-white/65 sm:text-xs">
                            FOTO #{{
                                String(capturedShots.length + 1).padStart(
                                    2,
                                    "0",
                                )
                            }}
                        </span>
                        <span style="
                                font-size: clamp(6rem, 15vw, 14rem);
                                line-height: 0.9;
                            "
                            class="animate-pulse font-light tracking-[-0.08em] text-white drop-shadow-[0_15px_30px_rgba(0,0,0,0.9)]">
                            {{ countdown }}
                        </span>
                    </div>
                </transition>

                <!-- Error Kamera -->
                <div v-if="cameraError" @click.stop
                    class="absolute inset-0 z-20 flex flex-col items-center justify-center bg-black/85 p-6 text-center backdrop-blur-sm">
                    <p class="font-mono text-[10px] tracking-[0.22em] text-red-400">
                        CAMERA INPUT NOT DETECTED
                    </p>
                    <p class="mt-2 max-w-md font-mono text-xs leading-relaxed text-neutral-300">
                        {{ cameraError }}
                    </p>
                    <button type="button" @click.stop="initCamera" :disabled="isCheckingCamera"
                        class="mt-5 border border-white bg-white px-5 py-2.5 font-mono text-[10px] font-semibold tracking-[0.18em] text-black transition-colors hover:bg-neutral-200 disabled:opacity-40">
                        {{
                            isCheckingCamera
                                ? "MENGECEK KAMERA..."
                                : "COBA DETEKSI ULANG"
                        }}
                    </button>
                </div>

                <!-- Action Bar Bawah Kamera -->
                <!-- Notifikasi Error Pengambilan Foto DSLR -->
                <div v-if="captureError" @click.stop
                    class="absolute right-3 bottom-20 left-3 z-30 flex items-center justify-between gap-3 border border-red-500/70 bg-red-950/90 px-4 py-2.5 text-xs text-red-100 backdrop-blur-sm sm:right-5 sm:bottom-24 sm:left-5">
                    <span class="font-mono text-[10px] leading-relaxed sm:text-xs">
                        {{ captureError }}
                    </span>
                    <button type="button" @click="captureError = ''"
                        class="shrink-0 border border-red-400/50 px-2 py-0.5 font-mono text-[10px] hover:bg-red-800">
                        TUTUP
                    </button>
                </div>
                <div v-if="isCameraReady && !cameraError"
                    class="absolute right-3 bottom-3 left-3 z-20 flex items-center justify-between gap-3 sm:right-5 sm:bottom-5 sm:left-5">
                    <span
                        class="hidden border border-white/20 bg-black/50 px-2.5 py-1.5 font-mono text-[9px] tracking-[0.14em] text-white/75 backdrop-blur-sm sm:inline-block">
                        TAP LAYAR: MIRROR • SPASI / TOMBOL: JEPRET
                    </span>

                    <button type="button" @click.stop="takeSingleShot" :disabled="isCapturing || isFinishing"
                        class="flex w-full items-center justify-center gap-3 border border-white bg-white px-6 py-3.5 text-xs font-bold tracking-[0.18em] text-black transition-all hover:bg-neutral-200 active:scale-[0.98] disabled:opacity-40 sm:w-auto sm:px-8">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z" />
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                                d="M15 13a3 3 0 11-6 0 3 3 0 016 0z" />
                        </svg>
                        <span>{{
                            isCapturing
                                ? captureStatusText || "MENGAMBIL FOTO..."
                                : "AMBIL FOTO"
                        }}</span>
                    </button>
                </div>
            </section>

            <!-- 02. GALERI HASIL FOTO SELAMA SESI (Menggantikan Preview Frame) -->
            <section class="flex min-h-0 flex-col overflow-hidden border border-neutral-700 bg-[#050505]"
                aria-label="Hasil foto selama sesi">
                <div
                    class="flex shrink-0 items-center justify-between gap-3 border-b border-neutral-800 px-3 py-2.5 sm:px-4 sm:py-3">
                    <div>
                        <p class="font-mono text-[9px] tracking-[0.2em] text-neutral-500 sm:text-[10px]">
                            02 / SESSION SHOTS
                        </p>
                        <h2 class="mt-1 text-xs font-medium tracking-[0.12em] text-white sm:text-sm">
                            HASIL FOTO SESI INI
                        </h2>
                    </div>
                    <div class="text-right">
                        <p class="font-mono text-[8px] tracking-[0.15em] text-neutral-500 sm:text-[9px]">
                            MIN. POSE FRAME
                        </p>
                        <p class="mt-1 font-mono text-xs tabular-nums" :class="capturedShots.length >= recommendedPoses
                            ? 'text-emerald-400'
                            : 'text-neutral-300'
                            ">
                            {{ capturedShots.length }} / {{ recommendedPoses }}+
                        </p>
                    </div>
                </div>

                <!-- Daftar Foto Terambil -->
                <div ref="galleryScrollRef" class="min-h-0 flex-1 overflow-y-auto p-3 sm:p-4">
                    <div v-if="capturedShots.length > 0" class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 lg:grid-cols-2">
                        <div v-for="(shot, index) in capturedShots" :key="shot.tempId"
                            class="relative aspect-[4/3] overflow-hidden border border-neutral-800 bg-neutral-950">
                            <img :src="shot.previewUrl" :alt="`Foto ${index + 1}`" class="h-full w-full object-cover" />
                            <span
                                class="absolute top-1.5 left-1.5 bg-black/75 px-2 py-0.5 font-mono text-[9px] font-semibold tracking-widest text-white">
                                #{{ String(index + 1).padStart(2, "0") }}
                            </span>

                            <!-- Status Upload -->
                            <span v-if="shot.uploading"
                                class="absolute right-1.5 bottom-1.5 bg-black/80 px-1.5 py-0.5 font-mono text-[8px] text-amber-300">
                                MENYIMPAN...
                            </span>
                            <button v-else-if="shot.failed" type="button" @click="uploadShotInBackground(shot)"
                                class="absolute right-1.5 bottom-1.5 bg-red-600 px-2 py-0.5 font-mono text-[8px] font-bold text-white hover:bg-red-500">
                                GAGAL • ULANGI
                            </button>
                            <span v-else-if="shot.uploaded"
                                class="absolute right-1.5 bottom-1.5 bg-emerald-600/90 px-1.5 py-0.5 font-mono text-[8px] text-white">
                                TERSIMPAN
                            </span>
                        </div>
                    </div>

                    <div v-else
                        class="flex h-full min-h-40 flex-col items-center justify-center border border-dashed border-neutral-800 px-6 text-center">
                        <p class="font-mono text-xs tracking-[0.16em] text-neutral-400">
                            BELUM ADA FOTO TERAMBIL
                        </p>
                        <p class="mt-2 text-[11px] leading-relaxed text-neutral-500">
                            Tekan <strong class="text-white">AMBIL FOTO</strong>
                            di layar kamera. Anda bebas mengambil foto lebih
                            dari {{ recommendedPoses }} kali selama waktu 5
                            menit masih berjalan.
                        </p>
                    </div>
                </div>

                <!-- Footer Tombol Selesai -->
                <div class="shrink-0 space-y-2.5 border-t border-neutral-800 px-3 py-3 sm:px-4">
                    <p class="font-mono text-[9px] leading-relaxed tracking-[0.06em] text-neutral-400">
                        Frame masih bisa diganti di halaman berikutnya, namun
                        Anda tidak dapat kembali mengambil foto setelah lanjut.
                    </p>
                    <button type="button" @click="finishAndSelectPhotos" :disabled="capturedShots.length === 0 ||
                        isCapturing ||
                        isFinishing
                        "
                        class="flex w-full items-center justify-between border border-white bg-white px-4 py-3 text-left text-black transition-colors hover:bg-neutral-200 disabled:cursor-not-allowed disabled:opacity-35">
                        <span class="text-[10px] font-bold tracking-[0.16em] sm:text-xs">
                            {{
                                isFinishing
                                    ? uploadingCount > 0
                                        ? `MENYELESAIKAN UPLOAD (${uploadingCount})...`
                                        : "MEMBUKA PILIH FOTO..."
                                    : `SELESAI & PILIH FOTO (${capturedShots.length})`
                            }}
                        </span>
                        <span class="text-lg leading-none">→</span>
                    </button>
                </div>
            </section>
        </main>
    </div>
</template>

<style scoped>
.scale-fade-enter-active,
.scale-fade-leave-active {
    transition: all 0.35s cubic-bezier(0.34, 1.56, 0.64, 1);
}

.scale-fade-enter-from {
    opacity: 0;
    transform: scale(0.6);
}

.scale-fade-leave-to {
    opacity: 1;
    transform: scale(1.3);
}
</style>