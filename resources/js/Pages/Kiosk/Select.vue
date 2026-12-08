<script setup>
import { Head, useForm, router } from "@inertiajs/vue3";
import { ref, computed, watch, onMounted, onBeforeUnmount } from "vue";

const props = defineProps({
    session: Object,
    frame: Object,
    frames: {
        type: Array,
        default: () => [],
    },
    shots: {
        type: Array,
        default: () => [],
    },
});

const previewCanvasRef = ref(null);
const activeTab = ref("photos"); // 'photos' | 'frames'
const activeFrame = ref(props.frame || props.frames[0] || null);
const overlayImage = ref(null);
const loadedShotImages = ref({}); // { [shotId]: HTMLImageElement }
const uploadError = ref("");

// Slot pose yang sedang aktif dipilih (index 0-based)
const activeSlotIndex = ref(0);

// Daftar shot ID yang terpasang di tiap pose: [shotIdPose1, shotIdPose2, ...]
const selectedShotIds = ref([]);

// Filter Warna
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

const slotsConfig = computed(() => {
    const raw = activeFrame.value?.slots_config;
    if (!raw) return [];
    return typeof raw === "string" ? JSON.parse(raw) : raw;
});

// Prioritaskan jumlah kotak pada slotsConfig agar selalu sinkron dengan frame 4R/2R
const totalPoses = computed(
    () =>
        slotsConfig.value.length ||
        activeFrame.value?.total_poses ||
        activeFrame.value?.pose_count ||
        3,
);

const isAllSlotsFilled = computed(() => {
    if (totalPoses.value <= 0) return false;
    for (let i = 0; i < totalPoses.value; i++) {
        if (!selectedShotIds.value[i]) return false;
    }
    return true;
});

const form = useForm({
    frame_id: activeFrame.value?.id || null,
    composite_image: "",
    selected_shot_ids: [],
    filter: "normal",
});

// Tangkap error HTTP non-Inertia (misalnya 413 Payload Too Large pada 4R atau 500)
let removeInvalidListener = null;
let removeExceptionListener = null;

// Helper: Muat semua foto sesi ke memori agar render kanvas instan
const preloadShotImages = async () => {
    await Promise.all(
        props.shots.map(
            (shot) =>
                new Promise((resolve) => {
                    const img = new Image();
                    img.crossOrigin = "anonymous";
                    img.onload = () => {
                        loadedShotImages.value[shot.id] = img;
                        resolve();
                    };
                    img.onerror = resolve;
                    img.src = shot.photo_url;
                }),
        ),
    );
};

// Helper: Muat PNG overlay frame aktif
const loadActiveFrameOverlay = async () => {
    overlayImage.value = null;
    const src =
        activeFrame.value?.overlay_path || activeFrame.value?.preview_url;
    if (!src) {
        renderFrameCanvas();
        return;
    }

    await new Promise((resolve) => {
        const img = new Image();
        img.crossOrigin = "anonymous";
        img.onload = () => {
            overlayImage.value = img;
            resolve();
        };
        img.onerror = resolve;
        img.src = src;
    });

    renderFrameCanvas();
};

// Sesuaikan array selectedShotIds saat jumlah pose berubah (misal ganti frame)
const syncSlotsWithFrame = () => {
    const target = totalPoses.value;
    const next = selectedShotIds.value.slice(0, target);

    for (let i = 0; i < target; i++) {
        if (!next[i] && props.shots.length > 0) {
            next[i] = props.shots[i % props.shots.length].id;
        }
    }

    selectedShotIds.value = next;
    if (activeSlotIndex.value >= target) {
        activeSlotIndex.value = 0;
    }
};

// Crop & Draw Cover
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

// Render Kanvas Preview (forExport = true menghilangkan garis highlight slot aktif)
const renderFrameCanvas = (forExport = false) => {
    const canvas = previewCanvasRef.value;
    if (!canvas || !activeFrame.value) return;
    const ctx = canvas.getContext("2d");

    const canvasWidth = activeFrame.value.canvas_width || 1200;
    const canvasHeight = activeFrame.value.canvas_height || 1800;

    canvas.width = canvasWidth;
    canvas.height = canvasHeight;

    ctx.fillStyle = "#ffffff";
    ctx.fillRect(0, 0, canvasWidth, canvasHeight);

    const activeFilter =
        filterOptions.find((f) => f.value === selectedFilter.value)
            ?.filterStyle || "none";

    slotsConfig.value.forEach((slot) => {
        const poseIndex = (slot.pose || 1) - 1;
        const shotId = selectedShotIds.value[poseIndex];
        const photoImg = shotId ? loadedShotImages.value[shotId] : null;

        if (photoImg) {
            ctx.save();
            ctx.filter = activeFilter;
            drawCoverImage(
                ctx,
                photoImg,
                slot.x,
                slot.y,
                slot.width,
                slot.height,
            );
            ctx.restore();
        } else {
            ctx.fillStyle = "#1f2937";
            ctx.fillRect(slot.x, slot.y, slot.width, slot.height);
            ctx.fillStyle = "#9ca3af";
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

    // Highlight slot aktif hanya di preview (tidak ikut tercetak)
    if (!forExport) {
        const activeSlot = slotsConfig.value.find(
            (s) => (s.pose || 1) - 1 === activeSlotIndex.value,
        );
        if (activeSlot) {
            ctx.save();
            ctx.strokeStyle = "#f59e0b";
            ctx.lineWidth = Math.max(6, Math.round(canvasWidth * 0.008));
            ctx.strokeRect(
                activeSlot.x,
                activeSlot.y,
                activeSlot.width,
                activeSlot.height,
            );
            ctx.restore();
        }
    }
};

// Klik foto di galeri -> masukkan ke slot aktif, lalu geser ke slot berikutnya
const assignShotToActiveSlot = (shotId) => {
    selectedShotIds.value[activeSlotIndex.value] = shotId;
    activeSlotIndex.value = (activeSlotIndex.value + 1) % totalPoses.value;
    renderFrameCanvas();
};

// Klik langsung pada slot di kanvas preview untuk mengganti slot aktif
const handleCanvasClick = (event) => {
    const canvas = previewCanvasRef.value;
    if (!canvas) return;

    const rect = canvas.getBoundingClientRect();
    const clickX = (event.clientX - rect.left) * (canvas.width / rect.width);
    const clickY = (event.clientY - rect.top) * (canvas.height / rect.height);

    const clickedSlot = slotsConfig.value.find(
        (slot) =>
            clickX >= slot.x &&
            clickX <= slot.x + slot.width &&
            clickY >= slot.y &&
            clickY <= slot.y + slot.height,
    );

    if (clickedSlot) {
        activeSlotIndex.value = (clickedSlot.pose || 1) - 1;
        activeTab.value = "photos";
        renderFrameCanvas();
    }
};

// Cari daftar pose yang memakai shot ini (untuk badge di thumbnail galeri)
const getPoseBadgesForShot = (shotId) => {
    const poses = [];
    selectedShotIds.value.forEach((id, idx) => {
        if (id === shotId) poses.push(idx + 1);
    });
    return poses;
};

// Ganti Frame
const selectFrame = async (newFrame) => {
    uploadError.value = "";
    activeFrame.value = newFrame;
    syncSlotsWithFrame();
    await loadActiveFrameOverlay();
};

// Ganti Filter
const changeFilter = (filterKey) => {
    selectedFilter.value = filterKey;
    renderFrameCanvas();
};

// Simpan & Lanjut Cetak
const submitFinalPhoto = () => {
    if (form.processing || !isAllSlotsFilled.value || !activeFrame.value) {
        return;
    }

    uploadError.value = "";
    form.clearErrors();

    // Reset kunci auto-print agar halaman Result pasti memicu cetak ulang
    if (props.session?.id) {
        sessionStorage.removeItem(`printed_session_${props.session.id}`);
    }

    // Render bersih tanpa garis kuning highlight
    renderFrameCanvas(true);

    const canvas = previewCanvasRef.value;
    form.frame_id = activeFrame.value.id;
    // Kualitas 0.90 lebih aman dari limit upload 4R tanpa menurunkan ketajaman cetak
    form.composite_image = canvas.toDataURL("image/jpeg", 0.9);
    form.selected_shot_ids = selectedShotIds.value.slice(0, totalPoses.value);
    form.filter = selectedFilter.value;

    form.post(route("kiosk.session.upload", { session: props.session.id }), {
        forceFormData: true,
        onError: (errors) => {
            const detail = Object.entries(errors)
                .map(([field, msg]) => `${field}: ${msg}`)
                .join(" | ");
            uploadError.value =
                detail || "Gagal mengunggah foto hasil komposit ke server.";
            console.error("Gagal upload foto:", errors);
            renderFrameCanvas(false);
        },
    });
};

watch(activeSlotIndex, () => renderFrameCanvas());

onMounted(async () => {
    removeInvalidListener = router.on("invalid", (event) => {
        const res = event.detail.response;
        const status = res?.status || "Unknown";
        const body =
            typeof res?.data === "string"
                ? res.data
                      .replace(/<[^>]*>?/gm, " ")
                      .replace(/\s+/g, " ")
                      .trim()
                      .slice(0, 250)
                : JSON.stringify(res?.data || {});
        uploadError.value = `HTTP ${status}: ${body || res?.statusText || "Server menolak upload"}`;
        renderFrameCanvas(false);
    });

    removeExceptionListener = router.on("exception", (event) => {
        uploadError.value = `Network Error: ${
            event.detail.exception?.message || String(event.detail.exception)
        }`;
        renderFrameCanvas(false);
    });

    await preloadShotImages();
    syncSlotsWithFrame();
    await loadActiveFrameOverlay();
});

onBeforeUnmount(() => {
    if (removeInvalidListener) removeInvalidListener();
    if (removeExceptionListener) removeExceptionListener();
});
</script>

<template>
    <Head title="Pilih Foto & Frame - SelfBooth" />

    <div
        class="fixed inset-0 h-screen w-screen overflow-hidden bg-[#080808] font-sans text-white select-none"
    >
        <!-- Ambient background -->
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

        <!-- HEADER -->
        <header
            class="relative z-10 flex h-[68px] shrink-0 items-center justify-between border-b border-neutral-800 px-4 sm:px-6 lg:px-8"
        >
            <div class="flex min-w-0 items-center gap-3 sm:gap-4">
                <div class="flex shrink-0 items-center gap-1.5">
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
                        PILIH FOTO &amp; FRAME
                    </h1>
                </div>
            </div>

            <div class="flex items-center gap-3">
                <span
                    class="hidden border border-neutral-700 bg-neutral-900 px-3 py-1.5 font-mono text-[10px] tracking-[0.14em] text-neutral-300 sm:inline-block"
                >
                    FRAME: {{ activeFrame?.name }}
                </span>
                <span
                    class="border border-amber-400/60 bg-amber-500/10 px-3 py-1.5 font-mono text-[10px] font-semibold tracking-[0.14em] text-amber-300"
                >
                    EDIT POSE {{ String(activeSlotIndex + 1).padStart(2, "0") }}
                    / {{ String(totalPoses).padStart(2, "0") }}
                </span>
            </div>
        </header>

        <!-- MAIN WORKSPACE -->
        <main
            class="relative z-10 mx-auto grid h-[calc(100vh-68px)] w-full max-w-[1800px] grid-rows-[minmax(0,1fr)_minmax(0,1fr)] gap-3 p-3 sm:gap-4 sm:p-4 lg:grid-cols-[minmax(320px,0.9fr)_minmax(0,1.4fr)] lg:grid-rows-1 lg:px-6 lg:py-5 xl:px-8"
        >
            <!-- 01. LIVE FRAME PREVIEW -->
            <section
                class="flex min-h-0 flex-col overflow-hidden border border-neutral-700 bg-[#050505]"
            >
                <div
                    class="flex shrink-0 items-center justify-between border-b border-neutral-800 px-4 py-2.5"
                >
                    <div>
                        <p
                            class="font-mono text-[9px] tracking-[0.2em] text-neutral-500"
                        >
                            01 / PREVIEW FRAME
                        </p>
                        <p
                            class="mt-0.5 text-[11px] tracking-[0.08em] text-neutral-300"
                        >
                            Ketuk kotak pose di frame untuk memilih slot
                        </p>
                    </div>
                </div>

                <!-- Canvas -->
                <div
                    class="relative flex min-h-0 flex-1 items-center justify-center overflow-hidden bg-[radial-gradient(ellipse_at_center,#202020_0%,#090909_72%)] p-3 sm:p-5"
                >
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
                        class="block cursor-pointer border border-neutral-600 bg-white shadow-[0_18px_50px_rgba(0,0,0,0.6)]"
                    ></canvas>
                </div>

                <!-- Tombol Pilih Slot Pose Cepat -->
                <div
                    class="flex shrink-0 flex-wrap gap-1.5 border-t border-neutral-800 px-3 py-2.5 sm:px-4"
                >
                    <button
                        v-for="pose in totalPoses"
                        :key="pose"
                        type="button"
                        @click="
                            activeSlotIndex = pose - 1;
                            activeTab = 'photos';
                        "
                        :class="[
                            'border px-2.5 py-1.5 font-mono text-[10px] tracking-[0.12em] transition',
                            activeSlotIndex === pose - 1
                                ? 'border-amber-400 bg-amber-400 font-bold text-black'
                                : 'border-neutral-700 bg-neutral-900 text-neutral-300 hover:border-white',
                        ]"
                    >
                        POSE {{ String(pose).padStart(2, "0") }}
                    </button>
                </div>
            </section>

            <!-- 02. PANEL PILIH FOTO, GANTI FRAME & FILTER -->
            <section
                class="flex min-h-0 flex-col overflow-hidden border border-neutral-700 bg-[#050505]"
            >
                <!-- Tab Switcher -->
                <div
                    class="grid shrink-0 grid-cols-2 border-b border-neutral-800"
                >
                    <button
                        type="button"
                        @click="activeTab = 'photos'"
                        :class="[
                            'py-3 font-mono text-[10px] font-semibold tracking-[0.18em] uppercase transition sm:text-xs',
                            activeTab === 'photos'
                                ? 'bg-white text-black'
                                : 'bg-[#090909] text-neutral-400 hover:text-white',
                        ]"
                    >
                        02 / Pilih Foto ({{ shots.length }})
                    </button>
                    <button
                        type="button"
                        @click="activeTab = 'frames'"
                        :class="[
                            'border-l border-neutral-800 py-3 font-mono text-[10px] font-semibold tracking-[0.18em] uppercase transition sm:text-xs',
                            activeTab === 'frames'
                                ? 'bg-white text-black'
                                : 'bg-[#090909] text-neutral-400 hover:text-white',
                        ]"
                    >
                        03 / Ganti Frame ({{ frames.length }})
                    </button>
                </div>

                <!-- Konten Tab -->
                <div class="min-h-0 flex-1 overflow-y-auto p-3 sm:p-4">
                    <!-- TAB PILIH FOTO -->
                    <div
                        v-if="activeTab === 'photos'"
                        class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 md:grid-cols-4"
                    >
                        <button
                            v-for="(shot, index) in shots"
                            :key="shot.id"
                            type="button"
                            @click="assignShotToActiveSlot(shot.id)"
                            :class="[
                                'group relative aspect-[4/3] overflow-hidden border bg-neutral-950 text-left transition active:scale-[0.97]',
                                getPoseBadgesForShot(shot.id).length > 0
                                    ? 'border-amber-400 ring-1 ring-amber-400/60'
                                    : 'border-neutral-800 hover:border-white',
                            ]"
                        >
                            <img
                                :src="shot.photo_url"
                                :alt="`Shot ${index + 1}`"
                                class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.03]"
                            />
                            <span
                                class="absolute top-1.5 left-1.5 bg-black/75 px-1.5 py-0.5 font-mono text-[9px] text-white"
                            >
                                #{{ String(index + 1).padStart(2, "0") }}
                            </span>
                            <div
                                v-if="getPoseBadgesForShot(shot.id).length > 0"
                                class="absolute right-1.5 bottom-1.5 flex flex-wrap justify-end gap-1"
                            >
                                <span
                                    v-for="p in getPoseBadgesForShot(shot.id)"
                                    :key="p"
                                    class="bg-amber-400 px-1.5 py-0.5 font-mono text-[9px] font-bold text-black"
                                >
                                    P{{ p }}
                                </span>
                            </div>
                        </button>
                    </div>

                    <!-- TAB GANTI FRAME -->
                    <div
                        v-else
                        class="grid grid-cols-2 gap-3 sm:grid-cols-3 md:grid-cols-4"
                    >
                        <button
                            v-for="item in frames"
                            :key="item.id"
                            type="button"
                            @click="selectFrame(item)"
                            :class="[
                                'flex flex-col border bg-[#090909] p-2.5 text-left transition active:scale-[0.98]',
                                activeFrame?.id === item.id
                                    ? 'border-white ring-1 ring-white'
                                    : 'border-neutral-800 hover:border-neutral-500',
                            ]"
                        >
                            <div
                                class="flex aspect-[2/3] w-full items-center justify-center overflow-hidden border border-neutral-800 bg-neutral-950 p-1.5"
                            >
                                <img
                                    :src="item.preview_url || item.overlay_path"
                                    :alt="item.name"
                                    class="max-h-full w-auto object-contain"
                                />
                            </div>
                            <p
                                class="mt-2 truncate text-[11px] font-semibold uppercase tracking-[0.04em] text-white"
                            >
                                {{ item.name }}
                            </p>
                            <p
                                class="mt-0.5 font-mono text-[9px] text-neutral-400"
                            >
                                {{ item.total_poses || item.pose_count || 3 }}
                                POSE
                            </p>
                        </button>
                    </div>
                </div>

                <!-- FILTER + ERROR + TOMBOL SIMPAN & CETAK -->
                <div
                    class="shrink-0 space-y-3 border-t border-neutral-800 px-3 py-3 sm:px-4"
                >
                    <div
                        v-if="uploadError"
                        class="border border-red-500/60 bg-red-500/10 px-3 py-2 font-mono text-[10px] text-red-300 break-words"
                    >
                        — {{ uploadError }}
                    </div>

                    <div class="flex flex-wrap items-center gap-1.5">
                        <span
                            class="mr-1 font-mono text-[9px] tracking-[0.16em] text-neutral-500"
                        >
                            FILTER:
                        </span>
                        <button
                            v-for="filter in filterOptions"
                            :key="filter.value"
                            type="button"
                            @click="changeFilter(filter.value)"
                            :class="[
                                'border px-2.5 py-1.5 text-[9px] tracking-[0.1em] transition sm:px-3 sm:text-[10px]',
                                selectedFilter === filter.value
                                    ? 'border-white bg-white font-semibold text-black'
                                    : 'border-neutral-700 bg-transparent text-neutral-400 hover:border-neutral-400 hover:text-white',
                            ]"
                        >
                            {{ filter.label.toUpperCase() }}
                        </button>
                    </div>

                    <button
                        type="button"
                        @click="submitFinalPhoto"
                        :disabled="!isAllSlotsFilled || form.processing"
                        class="flex w-full items-center justify-between border border-white bg-white px-5 py-3.5 text-left text-black transition-colors hover:bg-neutral-200 disabled:cursor-not-allowed disabled:opacity-40"
                    >
                        <span class="text-xs font-bold tracking-[0.16em]">
                            {{
                                form.processing
                                    ? "MENYIMPAN & MENYIAPKAN CETAK..."
                                    : "SIMPAN & CETAK FOTO"
                            }}
                        </span>
                        <span class="text-lg leading-none">→</span>
                    </button>
                </div>
            </section>
        </main>
    </div>
</template>