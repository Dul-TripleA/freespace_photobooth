<script setup>
import { Head, useForm, router } from "@inertiajs/vue3";
import { ref, computed, onMounted, onBeforeUnmount } from "vue";

const props = defineProps({
    session: Object,
    frame: Object,
});

// Referensi Elemen DOM
const videoRef = ref(null);
const previewCanvasRef = ref(null);

// State Webcam & Pemotretan
const stream = ref(null);
const isCameraReady = ref(false);
const cameraError = ref("");
const isCheckingCamera = ref(false);
const capturedPhotos = ref([]);
const countdown = ref(0);
const currentPose = ref(1);
const totalPoses = props.frame?.total_poses || 3;
const isSequenceRunning = ref(false);
const isFinished = ref(false);

// State Retake Per Pose
const isRetakeMode = ref(false);
const retakingPose = ref(null);

const completedCount = computed(
    () => capturedPhotos.value.filter(Boolean).length,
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

// State & Variabel Perekaman Live Photo (Video Pendek tiap Pose)
const livePhotos = ref([]);
let mediaRecorder = null;
let recordedChunks = [];

// State Filter Warna
const selectedFilter = ref("normal");
const filterOptions = [
    { label: "Normal", value: "normal", filterStyle: "none" },
    {
        label: "B&W",
        value: "bw",
        filterStyle: "grayscale(100%) contrast(120%)",
    },
    {
        label: "Vintage",
        value: "vintage",
        filterStyle: "sepia(50%) contrast(90%) brightness(105%)",
    },
    {
        label: "Warm",
        value: "warm",
        filterStyle: "sepia(30%) saturate(140%) brightness(102%)",
    },
    {
        label: "Vivid",
        value: "vivid",
        filterStyle: "saturate(160%) contrast(110%)",
    },
];

// Parser slots_config jika masih bertipe string JSON
const slotsConfig =
    typeof props.frame?.slots_config === "string"
        ? JSON.parse(props.frame.slots_config)
        : props.frame?.slots_config || [];

const overlayImage = ref(null);

// Form Upload Komposit + Foto Mentah + Live Photo
const form = useForm({
    composite_image: "",
    raw_photos: [],
    live_photos: [],
    filter: "normal",
});

// 1A. Load Aset Overlay & Render Kanvas
const initFrameAssets = async () => {
    const img = new Image();
    img.crossOrigin = "anonymous";
    img.src = props.frame.overlay_path;

    await new Promise((resolve) => {
        img.onload = () => {
            overlayImage.value = img;
            resolve();
        };
        img.onerror = () => {
            console.warn(
                "Gambar frame overlay belum ditemukan di " +
                    props.frame.overlay_path,
            );
            resolve();
        };
    });

    renderFrameCanvas();
};

// 1B. Inisialisasi Kamera (Prioritas USB Capture Card)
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
        // Deteksi otomatis USB Capture Card jika tersedia
        let captureCard = null;
        try {
            const devices = await navigator.mediaDevices.enumerateDevices();
            const videoInputs = devices.filter((d) => d.kind === "videoinput");
            captureCard = videoInputs.find((d) =>
                /usb|capture|hdmi|cam link|video/i.test(d.label),
            );
        } catch (e) {}

        const primaryConstraints = captureCard
            ? {
                  deviceId: { exact: captureCard.deviceId },
                  width: { ideal: 1920 },
                  height: { ideal: 1080 },
              }
            : {
                  width: { ideal: 1920 },
                  height: { ideal: 1080 },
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
            await videoRef.value.play().catch(() => {});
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
        } catch (e) {}
    }
    if (stream.value) {
        stream.value.getTracks().forEach((track) => track.stop());
        stream.value = null;
    }
};

// 1C. Timer Maksimal 5 Menit & Navigasi Kembali ke Pilih Frame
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
    if (isSessionTimedOut.value || form.processing) return;
    isSessionTimedOut.value = true;
    sessionStorage.removeItem(deadlineStorageKey.value);

    // Jika minimal sudah ada 1 foto yang terambil, otomatis lanjut simpan ke Result
    if (capturedPhotos.value.some(Boolean)) {
        submitComposite();
        return;
    }

    // Jika belum sempat foto sama sekali, matikan kamera dan kembali ke Welcome
    stopCamera();
    router.visit("/");
};

const goBackToFrame = () => {
    if (isSequenceRunning.value || form.processing) return;
    if (sessionTimerInterval) {
        clearInterval(sessionTimerInterval);
        sessionTimerInterval = null;
    }
    stopCamera();
    router.visit(`/kiosk/session/${props.session.id}/frame`);
};

// 2. Fungsi Crop & Draw Image dengan Rasio Cover
const drawCoverImage = (ctx, img, x, y, w, h) => {
    const imgRatio = img.width / img.height;
    const slotRatio = w / h;
    let sx, sy, sw, sh;

    if (imgRatio > slotRatio) {
        sh = img.height;
        sw = img.height * slotRatio;
        sx = (img.width - sw) / 2;
        sy = 0;
    } else {
        sw = img.width;
        sh = img.width / slotRatio;
        sx = 0;
        sy = (img.height - sh) / 2;
    }
    ctx.drawImage(img, sx, sy, sw, sh, x, y, w, h);
};

// 3. Render Ulang Frame Canvas
const renderFrameCanvas = () => {
    const canvas = previewCanvasRef.value;
    if (!canvas) return;
    const ctx = canvas.getContext("2d");

    const canvasWidth = props.frame.canvas_width || 1200;
    const canvasHeight = props.frame.canvas_height || 1800;

    canvas.width = canvasWidth;
    canvas.height = canvasHeight;

    ctx.fillStyle = "#ffffff";
    ctx.fillRect(0, 0, canvasWidth, canvasHeight);

    const activeFilter =
        filterOptions.find((f) => f.value === selectedFilter.value)
            ?.filterStyle || "none";

    slotsConfig.forEach((slot) => {
        const poseIndex = slot.pose - 1;
        const photoData = capturedPhotos.value[poseIndex];

        if (photoData) {
            ctx.save();
            ctx.filter = activeFilter;
            drawCoverImage(
                ctx,
                photoData,
                slot.x,
                slot.y,
                slot.width,
                slot.height,
            );
            ctx.restore();
        } else {
            ctx.fillStyle = "#2d3748";
            ctx.fillRect(slot.x, slot.y, slot.width, slot.height);
            ctx.fillStyle = "#718096";
            ctx.font = "bold 30px sans-serif";
            ctx.textAlign = "center";
            ctx.textBaseline = "middle";
            ctx.fillText(
                `Pose ${slot.pose}`,
                slot.x + slot.width / 2,
                slot.y + slot.height / 2,
            );
        }
    });

    if (overlayImage.value) {
        ctx.drawImage(overlayImage.value, 0, 0, canvasWidth, canvasHeight);
    }
};

// 4. Fungsi Perekaman Live Photo (WebM)
const getSupportedMimeType = () => {
    const types = [
        "video/webm;codecs=vp9",
        "video/webm;codecs=vp8",
        "video/webm",
        "video/mp4",
    ];
    return types.find((t) => MediaRecorder.isTypeSupported(t)) || "";
};

const startLivePhotoRecording = (mediaStream) => {
    if (!mediaStream || typeof MediaRecorder === "undefined") return;
    recordedChunks = [];

    try {
        const mimeType = getSupportedMimeType();
        mediaRecorder = mimeType
            ? new MediaRecorder(mediaStream, { mimeType })
            : new MediaRecorder(mediaStream);

        mediaRecorder.ondataavailable = (event) => {
            if (event.data && event.data.size > 0) {
                recordedChunks.push(event.data);
            }
        };

        mediaRecorder.start();
    } catch (err) {
        console.warn("Gagal memulai rekaman Live Photo:", err);
    }
};

const stopLivePhotoRecording = (poseIndex) => {
    return new Promise((resolve) => {
        if (!mediaRecorder || mediaRecorder.state === "inactive") {
            resolve();
            return;
        }

        mediaRecorder.onstop = () => {
            const mimeType = mediaRecorder.mimeType || "video/webm";
            const blob = new Blob(recordedChunks, { type: mimeType });
            const ext = mimeType.includes("mp4") ? "mp4" : "webm";
            const file = new File([blob], `live_pose_${poseIndex + 1}.${ext}`, {
                type: mimeType,
            });
            livePhotos.value[poseIndex] = file;
            resolve();
        };

        mediaRecorder.stop();
    });
};

// 5. Jepret Foto dari Video (Menimpa index pose tertentu)
const captureCurrentPose = (poseIndex) => {
    return new Promise((resolve) => {
        const video = videoRef.value;
        if (!video || !video.videoWidth) {
            resolve();
            return;
        }

        const offscreenCanvas = document.createElement("canvas");
        offscreenCanvas.width = video.videoWidth;
        offscreenCanvas.height = video.videoHeight;
        const ctx = offscreenCanvas.getContext("2d");

        // Efek cermin saat jepret
        ctx.translate(offscreenCanvas.width, 0);
        ctx.scale(-1, 1);
        ctx.drawImage(video, 0, 0);

        const img = new Image();
        img.src = offscreenCanvas.toDataURL("image/jpeg", 0.95);
        img.onload = () => {
            capturedPhotos.value[poseIndex] = img;
            renderFrameCanvas();
            resolve();
        };
    });
};

// Helper: Jalankan 1 siklus hitung mundur + jepret + Live Photo untuk pose tertentu
const runSinglePoseCapture = async (poseNumber) => {
    const poseIndex = poseNumber - 1;
    currentPose.value = poseNumber;

    for (let sec = 4; sec > 0; sec--) {
        if (isSessionTimedOut.value) return;
        countdown.value = sec;

        if (sec === 2 && stream.value) {
            startLivePhotoRecording(stream.value);
        }

        await new Promise((r) => setTimeout(r, 1000));
    }

    countdown.value = 0;
    if (isSessionTimedOut.value) return;

    await captureCurrentPose(poseIndex);

    await new Promise((r) => setTimeout(r, 400));
    await stopLivePhotoRecording(poseIndex);
};

// 6A. Urutan Hitung Mundur Otomatis Semua Pose (Sesi Awal)
const startCaptureSequence = async () => {
    if (isSessionTimedOut.value || isSequenceRunning.value) return;

    isSequenceRunning.value = true;
    isFinished.value = false;
    isRetakeMode.value = false;
    retakingPose.value = null;
    capturedPhotos.value = [];
    livePhotos.value = [];
    renderFrameCanvas();

    for (let pose = 1; pose <= totalPoses; pose++) {
        if (isSessionTimedOut.value) break;
        await runSinglePoseCapture(pose);

        if (pose < totalPoses && !isSessionTimedOut.value) {
            await new Promise((r) => setTimeout(r, 1400));
        }
    }

    isSequenceRunning.value = false;
    if (!isSessionTimedOut.value) {
        isFinished.value = true;
    }
};

// 6B. Foto Ulang HANYA 1 Pose yang Dipilih
const retakeSinglePose = async (poseNumber) => {
    if (
        isSequenceRunning.value ||
        form.processing ||
        isSessionTimedOut.value
    ) {
        return;
    }

    isRetakeMode.value = false;
    isSequenceRunning.value = true;
    isFinished.value = false;
    retakingPose.value = poseNumber;

    await runSinglePoseCapture(poseNumber);

    retakingPose.value = null;
    isSequenceRunning.value = false;
    if (!isSessionTimedOut.value) {
        isFinished.value = true;
    }
};

// 6C. Klik langsung pada slot foto di preview canvas untuk foto ulang pose tersebut
const handleCanvasClick = (event) => {
    if (
        !isFinished.value ||
        isSequenceRunning.value ||
        form.processing ||
        isSessionTimedOut.value
    ) {
        return;
    }

    const canvas = previewCanvasRef.value;
    if (!canvas) return;

    const rect = canvas.getBoundingClientRect();
    const scaleX = canvas.width / rect.width;
    const scaleY = canvas.height / rect.height;
    const clickX = (event.clientX - rect.left) * scaleX;
    const clickY = (event.clientY - rect.top) * scaleY;

    const clickedSlot = slotsConfig.find(
        (slot) =>
            clickX >= slot.x &&
            clickX <= slot.x + slot.width &&
            clickY >= slot.y &&
            clickY <= slot.y + slot.height,
    );

    if (clickedSlot) {
        retakeSinglePose(clickedSlot.pose);
    }
};

// 7. Ganti Filter
const changeFilter = (filterKey) => {
    selectedFilter.value = filterKey;
    renderFrameCanvas();
};

// 8. Unggah Hasil Komposit Akhir + Foto Mentah + Video Live Photo
const submitComposite = () => {
    if (form.processing) return;

    isRetakeMode.value = false;
    if (sessionTimerInterval) {
        clearInterval(sessionTimerInterval);
        sessionTimerInterval = null;
    }

    renderFrameCanvas();

    const canvas = previewCanvasRef.value;
    form.composite_image = canvas.toDataURL("image/jpeg", 0.95);
    form.raw_photos = capturedPhotos.value
        .filter(Boolean)
        .map((img) => img.src);
    form.live_photos = livePhotos.value.filter(Boolean);
    form.filter = selectedFilter.value;

    form.post(route("kiosk.session.upload", { session: props.session.id }), {
        forceFormData: true,
        onSuccess: () => {
            sessionStorage.removeItem(deadlineStorageKey.value);
            stopCamera();
        },
    });
};

onMounted(async () => {
    startFiveMinuteTimer();
    await initFrameAssets();
    await initCamera();
});

onBeforeUnmount(() => {
    if (sessionTimerInterval) clearInterval(sessionTimerInterval);
    stopCamera();
});
</script>

<template>
    <Head title="Sesi Foto & Frame Preview" />

    <div
        class="fixed inset-0 h-screen w-screen overflow-hidden bg-[#080808] font-sans text-white select-none"
    >
        <!-- Ambient editorial background -->
        <div class="pointer-events-none absolute inset-0 z-0 opacity-[0.045]">
            <div
                class="absolute inset-0"
                style="
                    background-image:
                        linear-gradient(to right, #ffffff 1px, transparent 1px),
                        linear-gradient(to bottom, #ffffff 1px, transparent 1px);
                    background-size: 110px 110px;
                "
            ></div>
        </div>
        <div
            class="pointer-events-none absolute inset-0 z-0 bg-[radial-gradient(ellipse_at_50%_45%,transparent_0%,#080808_82%)]"
        ></div>

        <!-- Editorial header -->
        <header
            class="relative z-10 flex h-[68px] shrink-0 items-center justify-between border-b border-neutral-800 px-4 sm:px-6 lg:px-8"
        >
            <div class="flex min-w-0 items-center gap-3 sm:gap-4">
                <div
                    class="flex shrink-0 items-center gap-1.5"
                    aria-hidden="true"
                >
                    <span class="h-2.5 w-2.5 rounded-full bg-white"></span>
                    <span class="h-2.5 w-2.5 rounded-full bg-white"></span>
                    <span class="h-2.5 w-2.5 rounded-full bg-white"></span>
                </div>
                <div class="min-w-0 border-l border-neutral-700 pl-3 sm:pl-4">
                    <p
                        class="font-mono text-[9px] leading-none tracking-[0.18em] text-neutral-500 italic sm:text-[10px]"
                    >
                        Procold Studio
                    </p>
                    <h1
                        class="mt-1 truncate text-sm leading-none font-medium tracking-[0.16em] text-white sm:text-base"
                    >
                        SELFBOOTH
                    </h1>
                </div>

                <!-- Badge Sesi (jika multi-sesi Cash > 1) -->
                <div
                    v-if="(session?.max_sessions || 1) > 1"
                    class="hidden border border-emerald-500/40 bg-emerald-500/10 px-2.5 py-1 font-mono text-[9px] font-bold tracking-[0.16em] text-emerald-300 md:block"
                >
                    SESI {{ session.session_number || 1 }} /
                    {{ session.max_sessions }}
                </div>
            </div>

            <div class="flex shrink-0 items-center gap-2 sm:gap-3 lg:gap-4">
                <!-- Tombol Kembali Pilih Frame -->
                <button
                    type="button"
                    @click="goBackToFrame"
                    :disabled="isSequenceRunning || form.processing"
                    class="border border-neutral-700 bg-neutral-900 px-2.5 py-1.5 font-mono text-[9px] font-medium uppercase tracking-[0.14em] text-neutral-200 transition-colors hover:border-white hover:bg-white hover:text-black disabled:cursor-not-allowed disabled:opacity-30 sm:px-3 sm:text-[10px]"
                >
                    ← Ganti Frame
                </button>

                <!-- Timer Maksimal 5 Menit -->
                <div
                    class="flex items-center gap-1.5 border px-2.5 py-1.5 font-mono text-xs font-bold tabular-nums tracking-widest sm:gap-2 sm:px-3"
                    :class="
                        remainingSeconds <= 30
                            ? 'animate-pulse border-red-500 bg-red-500/20 text-red-400'
                            : remainingSeconds <= 60
                              ? 'border-amber-400/70 bg-amber-500/10 text-amber-300'
                              : 'border-neutral-700 bg-neutral-900 text-white'
                    "
                    title="Sisa waktu sesi pengambilan foto"
                >
                    <span
                        class="hidden text-[9px] font-normal tracking-[0.14em] text-neutral-400 sm:inline"
                    >
                        WAKTU
                    </span>
                    <span>{{ formattedTimeLeft }}</span>
                </div>

                <div class="hidden text-right lg:block">
                    <p
                        class="font-mono text-[9px] tracking-[0.18em] text-neutral-500"
                    >
                        SELECTED FRAME
                    </p>
                    <p
                        class="mt-1 max-w-40 truncate text-xs tracking-wide text-neutral-200"
                    >
                        {{ frame.name }}
                    </p>
                </div>

                <div
                    class="flex items-center gap-2 border border-neutral-700 px-2.5 py-1.5 sm:px-3"
                >
                    <span
                        class="hidden font-mono text-[9px] tracking-[0.15em] text-neutral-500 sm:inline sm:text-[10px]"
                    >
                        POSE
                    </span>
                    <span
                        class="font-mono text-xs font-medium tabular-nums text-white sm:text-sm"
                    >
                        {{
                            String(Math.min(currentPose, totalPoses)).padStart(
                                2,
                                "0",
                            )
                        }}
                        <span class="text-neutral-600">/</span>
                        {{ String(totalPoses).padStart(2, "0") }}
                    </span>
                </div>
            </div>
        </header>

        <!-- Main kiosk workspace: fixed viewport, no page scrolling -->
        <main
            class="relative z-10 mx-auto grid h-[calc(100vh-68px)] w-full max-w-[1800px] grid-rows-[minmax(0,1.08fr)_minmax(0,0.92fr)] gap-3 p-3 sm:gap-4 sm:p-4 lg:grid-cols-[minmax(0,1.58fr)_minmax(320px,0.82fr)] lg:grid-rows-1 lg:px-6 lg:py-5 xl:px-8"
        >
            <!-- 01. Live camera -->
            <section
                class="group relative min-h-0 overflow-hidden border border-neutral-700 bg-black"
                aria-label="Live camera preview"
            >
                <video
                    ref="videoRef"
                    autoplay
                    playsinline
                    style="transform: scaleX(-1)"
                    class="h-full w-full object-cover"
                ></video>

                <!-- Camera overlays -->
                <div
                    class="pointer-events-none absolute inset-0 bg-gradient-to-b from-black/65 via-transparent to-black/70"
                ></div>
                <div
                    class="pointer-events-none absolute inset-0 border-[10px] border-transparent sm:border-[14px]"
                >
                    <div
                        class="absolute left-0 top-0 h-5 w-5 border-l border-t border-white/45 sm:h-7 sm:w-7"
                    ></div>
                    <div
                        class="absolute right-0 top-0 h-5 w-5 border-r border-t border-white/45 sm:h-7 sm:w-7"
                    ></div>
                    <div
                        class="absolute bottom-0 left-0 h-5 w-5 border-b border-l border-white/45 sm:h-7 sm:w-7"
                    ></div>
                    <div
                        class="absolute right-0 bottom-0 h-5 w-5 border-r border-b border-white/45 sm:h-7 sm:w-7"
                    ></div>
                </div>

                <div
                    class="absolute top-3 right-3 left-3 flex items-start justify-between gap-3 sm:top-5 sm:right-5 sm:left-5"
                >
                    <div>
                        <p
                            class="font-mono text-[9px] tracking-[0.2em] text-white/70 sm:text-[10px]"
                        >
                            01 / LIVE VIEW
                        </p>
                        <p
                            class="mt-1 text-[10px] font-medium tracking-[0.12em] text-white sm:text-xs"
                        >
                            CAMERA PREVIEW
                        </p>
                    </div>
                    <span
                        class="border border-white/35 bg-black/45 px-2 py-1 font-mono text-[8px] tracking-[0.16em] text-white/85 backdrop-blur-sm sm:text-[9px]"
                    >
                        {{
                            cameraError
                                ? "NO CAMERA"
                                : isCheckingCamera
                                  ? "CONNECTING..."
                                  : retakingPose
                                    ? `RETAKE POSE ${String(retakingPose).padStart(2, "0")}`
                                    : isFinished
                                      ? "CAPTURE COMPLETE"
                                      : isSequenceRunning
                                        ? "CAPTURING"
                                        : "READY"
                        }}
                    </span>
                </div>

                <!-- Countdown animation -->
                <transition name="scale-fade">
                    <div
                        v-if="countdown > 0"
                        class="absolute inset-0 z-30 flex flex-col items-center justify-center bg-black/55 backdrop-blur-[2px]"
                    >
                        <span
                            class="mb-2 font-mono text-[9px] tracking-[0.28em] text-white/65 sm:text-xs"
                        >
                            {{
                                retakingPose
                                    ? `RETAKE POSE ${String(retakingPose).padStart(2, "0")}`
                                    : `POSE ${String(currentPose).padStart(2, "0")} / ${String(totalPoses).padStart(2, "0")}`
                            }}
                        </span>
                        <span
                            style="
                                font-size: clamp(6rem, 15vw, 14rem);
                                line-height: 0.9;
                            "
                            class="animate-pulse font-light tracking-[-0.08em] text-white drop-shadow-[0_15px_30px_rgba(0,0,0,0.9)]"
                        >
                            {{ countdown }}
                        </span>
                    </div>
                </transition>

                <!-- Overlay saat kamera tidak terdeteksi / error -->
                <div
                    v-if="cameraError"
                    class="absolute inset-0 z-20 flex flex-col items-center justify-center bg-black/85 p-6 text-center backdrop-blur-sm"
                >
                    <p
                        class="font-mono text-[10px] tracking-[0.22em] text-red-400"
                    >
                        CAMERA INPUT NOT DETECTED
                    </p>
                    <p
                        class="mt-2 max-w-md font-mono text-xs leading-relaxed text-neutral-300"
                    >
                        {{ cameraError }}
                    </p>
                    <button
                        type="button"
                        @click="initCamera"
                        :disabled="isCheckingCamera"
                        class="mt-5 border border-white bg-white px-5 py-2.5 font-mono text-[10px] font-semibold tracking-[0.18em] text-black transition-colors hover:bg-neutral-200 disabled:opacity-40"
                    >
                        {{
                            isCheckingCamera
                                ? "MENGECEK KAMERA..."
                                : "COBA DETEKSI ULANG"
                        }}
                    </button>
                </div>

                <!-- Start capture action -->
                <div
                    v-if="isCameraReady && !isSequenceRunning && !isFinished"
                    class="absolute right-3 bottom-3 left-3 z-20 flex justify-center sm:right-5 sm:bottom-5 sm:left-auto"
                >
                    <button
                        @click="startCaptureSequence"
                        class="flex w-full items-center justify-center gap-3 border border-white bg-white px-5 py-3 text-[10px] font-semibold tracking-[0.18em] text-black transition-all duration-300 hover:bg-neutral-200 active:scale-[0.98] sm:w-auto sm:px-7 sm:py-3.5 sm:text-xs"
                    >
                        <svg
                            class="h-4 w-4 sm:h-5 sm:w-5"
                            fill="none"
                            stroke="currentColor"
                            viewBox="0 0 24 24"
                        >
                            <path
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                stroke-width="1.7"
                                d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z"
                            />
                            <path
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                stroke-width="1.7"
                                d="M15 13a3 3 0 11-6 0 3 3 0 016 0z"
                            />
                        </svg>
                        <span>MULAI FOTO (AUTO)</span>
                        <span class="text-base leading-none">→</span>
                    </button>
                </div>

                <div
                    v-else-if="isSequenceRunning"
                    class="absolute right-4 bottom-4 left-4 z-20 flex items-center justify-between border-t border-white/25 pt-2.5 font-mono text-[9px] tracking-[0.16em] text-white/75 sm:right-5 sm:bottom-5 sm:left-5"
                >
                    <span>{{
                        retakingPose
                            ? "RETAKING SINGLE POSE"
                            : "SEQUENCE IN PROGRESS"
                    }}</span>
                    <span
                        >POSE {{ String(currentPose).padStart(2, "0") }} OF
                        {{ String(totalPoses).padStart(2, "0") }}</span
                    >
                </div>
            </section>

            <!-- 02. Composite frame preview -->
            <section
                class="flex min-h-0 flex-col overflow-hidden border border-neutral-700 bg-[#050505]"
                aria-label="Composite frame preview"
            >
                <div
                    class="flex shrink-0 items-center justify-between gap-3 border-b border-neutral-800 px-3 py-2.5 sm:px-4 sm:py-3"
                >
                    <div>
                        <p
                            class="font-mono text-[9px] tracking-[0.2em] text-neutral-500 sm:text-[10px]"
                        >
                            02 / OUTPUT
                        </p>
                        <h2
                            class="mt-1 text-xs font-medium tracking-[0.12em] text-white sm:text-sm"
                        >
                            LIVE FRAME COMPOSITE
                        </h2>
                    </div>
                    <div class="text-right">
                        <p
                            class="font-mono text-[8px] tracking-[0.15em] text-neutral-600 sm:text-[9px]"
                        >
                            PHOTOS
                        </p>
                        <p
                            class="mt-1 font-mono text-xs tabular-nums text-neutral-300 sm:text-sm"
                        >
                            {{ String(completedCount).padStart(2, "0")
                            }}<span class="text-neutral-600"> / </span
                            >{{ String(totalPoses).padStart(2, "0") }}
                        </p>
                    </div>
                </div>

                <div
                    class="relative flex min-h-0 flex-1 items-center justify-center overflow-hidden bg-[radial-gradient(ellipse_at_center,#202020_0%,#090909_72%)] p-2.5 sm:p-4"
                >
                    <div
                        class="pointer-events-none absolute inset-3 border border-white/[0.04] sm:inset-4"
                    ></div>
                    <canvas
                        ref="previewCanvasRef"
                        @click="handleCanvasClick"
                        style="
                            max-width: 100%;
                            max-height: 100%;
                            width: auto;
                            height: auto;
                            object-fit: contain;
                        "
                        :class="[
                            'relative z-10 block border bg-white shadow-[0_18px_50px_rgba(0,0,0,0.55)] transition-all duration-200',
                            isFinished
                                ? 'cursor-pointer border-neutral-500 hover:border-white'
                                : 'border-neutral-600',
                            isRetakeMode ? 'ring-2 ring-white/80' : '',
                        ]"
                        :title="
                            isFinished
                                ? 'Klik foto di frame untuk mengulang pose tersebut'
                                : ''
                        "
                    ></canvas>

                    <!-- Petunjuk tap langsung di frame saat selesai -->
                    <div
                        v-if="isFinished && isRetakeMode"
                        class="pointer-events-none absolute bottom-3 left-1/2 z-20 -translate-x-1/2 border border-white/40 bg-black/80 px-3 py-1 font-mono text-[9px] tracking-[0.14em] text-white backdrop-blur-sm"
                    >
                        TAP FOTO DI FRAME ATAU PILIH POSE DI BAWAH
                    </div>
                </div>

                <!-- Filter & Retake controls appear after capture is complete -->
                <div
                    class="shrink-0 border-t border-neutral-800 px-3 py-2.5 sm:px-4 sm:py-3"
                >
                    <!-- MODE PILIH POSE UNTUK FOTO ULANG -->
                    <div v-if="isFinished && isRetakeMode">
                        <div class="mb-2 flex items-center justify-between gap-2">
                            <span
                                class="font-mono text-[9px] tracking-[0.17em] text-white sm:text-[10px]"
                            >
                                PILIH POSE YANG DIULANG
                            </span>
                            <button
                                type="button"
                                @click="isRetakeMode = false"
                                class="font-mono text-[9px] tracking-[0.14em] text-neutral-400 hover:text-white"
                            >
                                BATAL ✕
                            </button>
                        </div>
                        <div class="grid grid-cols-3 gap-2">
                            <button
                                v-for="pose in totalPoses"
                                :key="pose"
                                type="button"
                                @click="retakeSinglePose(pose)"
                                class="border border-white/60 bg-neutral-900 py-2.5 font-mono text-[10px] font-semibold tracking-[0.14em] text-white transition-colors hover:border-white hover:bg-white hover:text-black active:scale-95"
                            >
                                POSE {{ String(pose).padStart(2, "0") }}
                            </button>
                        </div>
                    </div>

                    <!-- MODE NORMAL (FILTER + AKSI AKHIR) -->
                    <template v-else>
                        <div v-if="isFinished" class="mb-2.5 sm:mb-3">
                            <div
                                class="mb-2 flex items-center justify-between gap-2"
                            >
                                <span
                                    class="font-mono text-[9px] tracking-[0.17em] text-neutral-400 sm:text-[10px]"
                                >
                                    COLOR TREATMENT
                                </span>
                                <span
                                    class="font-mono text-[8px] tracking-[0.12em] text-neutral-600 sm:text-[9px]"
                                >
                                    SELECT FILTER
                                </span>
                            </div>
                            <div class="flex flex-wrap gap-1.5 sm:gap-2">
                                <button
                                    v-for="filter in filterOptions"
                                    :key="filter.value"
                                    @click="changeFilter(filter.value)"
                                    :class="[
                                        'border px-2.5 py-1.5 text-[9px] tracking-[0.1em] transition-colors duration-200 sm:px-3 sm:text-[10px]',
                                        selectedFilter === filter.value
                                            ? 'border-white bg-white font-semibold text-black'
                                            : 'border-neutral-700 bg-transparent text-neutral-400 hover:border-neutral-400 hover:text-white',
                                    ]"
                                >
                                    {{ filter.label.toUpperCase() }}
                                </button>
                            </div>
                        </div>

                        <div
                            v-else
                            class="mb-2.5 flex items-center justify-between gap-2 border-b border-neutral-800 pb-2.5 sm:mb-3 sm:pb-3"
                        >
                            <span
                                class="font-mono text-[8px] tracking-[0.14em] text-neutral-500 sm:text-[9px]"
                            >
                                {{
                                    retakingPose
                                        ? `RETAKING POSE ${String(retakingPose).padStart(2, "0")}...`
                                        : isSequenceRunning
                                          ? "AUTO CAPTURE IN PROGRESS"
                                          : "READY WHEN YOU ARE"
                                }}
                            </span>
                            <span
                                class="font-mono text-[8px] tracking-[0.12em] text-neutral-600 sm:text-[9px]"
                            >
                                {{ completedCount }} / {{ totalPoses }} COMPLETED
                            </span>
                        </div>

                        <!-- Final actions -->
                        <div
                            class="flex w-full items-stretch justify-end gap-2 sm:gap-2.5"
                        >
                            <button
                                v-if="isFinished"
                                type="button"
                                @click="isRetakeMode = true"
                                :disabled="form.processing"
                                class="shrink-0 border border-neutral-600 px-3 py-2.5 text-[9px] font-medium tracking-[0.12em] text-neutral-300 transition-colors hover:border-white hover:bg-white hover:text-black disabled:opacity-40 sm:px-4 sm:text-[10px]"
                            >
                                FOTO ULANG
                            </button>
                            <button
                                v-if="isFinished"
                                type="button"
                                @click="submitComposite"
                                :disabled="form.processing"
                                class="flex min-w-0 flex-1 items-center justify-center gap-2 border border-white bg-white px-3 py-2.5 text-[9px] font-semibold tracking-[0.12em] text-black transition-colors hover:bg-neutral-200 disabled:cursor-not-allowed disabled:opacity-40 sm:px-4 sm:text-[10px]"
                            >
                                <span>{{
                                    form.processing
                                        ? "MENYIMPAN..."
                                        : "LANJUT & CETAK FOTO"
                                }}</span>
                                <span class="text-base leading-none">→</span>
                            </button>
                        </div>
                    </template>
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
    opacity: 0;
    transform: scale(1.3);
}
</style>