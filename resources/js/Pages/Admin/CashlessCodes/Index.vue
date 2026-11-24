<script setup>
import { Head, Link, useForm, router } from "@inertiajs/vue3";
import { computed, onMounted, onBeforeUnmount } from "vue";

const props = defineProps({
    sessions: {
        type: Array,
        default: () => [],
    },
    activeSessionId: {
        type: [String, Number],
        default: null,
    },
    defaultPrice: {
        type: Number,
        default: 25000,
    },
});

const form = useForm({
    amount: props.defaultPrice || 25000,
    max_sessions: 1,
    activate_now: true,
});

const activeSession = computed(() =>
    props.sessions.find(
        (s) =>
            props.activeSessionId !== null &&
            String(s.id) === String(props.activeSessionId),
    ),
);

const selectMaxSessions = (count) => {
    form.max_sessions = count;
    form.amount = (props.defaultPrice || 25000) * count;
};

const createSession = (activateNow) => {
    form.activate_now = activateNow;
    form.post("/admin/cashless-codes", {
        preserveScroll: true,
        onSuccess: () => {
            form.max_sessions = 1;
            form.amount = props.defaultPrice || 25000;
        },
    });
};

const activateSession = (id) => {
    router.post(
        `/admin/cashless-codes/${id}/activate`,
        {},
        { preserveScroll: true },
    );
};

const deactivateKiosk = () => {
    router.post(
        "/admin/cashless-codes/deactivate",
        {},
        { preserveScroll: true },
    );
};

const deleteSession = (id) => {
    if (!confirm("Hapus sesi standby ini?")) return;
    router.delete(`/admin/cashless-codes/${id}`, { preserveScroll: true });
};

const formatRupiah = (val) => "Rp " + Number(val || 0).toLocaleString("id-ID");

// Auto-refresh status setiap 5 detik (jeda saat form sedang dikirim)
let pollInterval = null;
onMounted(() => {
    pollInterval = setInterval(() => {
        if (form.processing) return;
        router.reload({
            only: ["sessions", "activeSessionId"],
            preserveScroll: true,
        });
    }, 5000);
});

onBeforeUnmount(() => {
    if (pollInterval) clearInterval(pollInterval);
});
</script>

<template>
    <Head title="Sesi Pembayaran Cash - Admin SelfBooth" />

    <div
        class="min-h-screen bg-[#050505] px-4 py-6 font-sans text-white sm:px-6 sm:py-8 lg:px-10"
    >
        <div class="mx-auto max-w-4xl space-y-6">
            <!-- HEADER -->
            <header
                class="flex flex-col gap-4 border-b border-neutral-800 pb-6 sm:flex-row sm:items-end sm:justify-between"
            >
                <div>
                    <Link
                        href="/admin"
                        class="inline-flex items-center gap-2 font-mono text-[10px] uppercase tracking-[0.2em] text-neutral-400 hover:text-white"
                    >
                        ← Kembali ke Control Center
                    </Link>
                    <h1
                        class="mt-3 text-3xl font-medium uppercase tracking-[-0.04em] sm:text-4xl"
                    >
                        Cash <span class="text-neutral-500">Sessions</span>
                    </h1>
                    <p class="mt-1 font-mono text-xs text-neutral-400">
                        Buat sesi pembayaran tunai (1–3x sesi foto) dan aktifkan
                        akses tombol Pembayaran Cash di layar Kiosk.
                    </p>
                </div>
            </header>

            <!-- STATUS KIOSK REAL-TIME -->
            <section
                class="flex flex-col justify-between gap-4 border p-5 sm:flex-row sm:items-center"
                :class="
                    activeSession
                        ? 'border-emerald-500/60 bg-emerald-500/10'
                        : 'border-neutral-800 bg-[#090909]'
                "
            >
                <div class="flex items-center gap-3.5">
                    <span
                        class="h-3 w-3 shrink-0 rounded-full"
                        :class="
                            activeSession
                                ? 'animate-ping bg-emerald-400'
                                : 'bg-neutral-600'
                        "
                    ></span>
                    <div>
                        <p
                            class="font-mono text-[10px] uppercase tracking-[0.2em] text-neutral-400"
                        >
                            Status Tombol Cash di Kiosk
                        </p>
                        <p
                            v-if="activeSession"
                            class="mt-1 font-mono text-sm font-bold text-emerald-400"
                        >
                            AKTIF — Sesi {{ activeSession.session_code }} ({{
                                activeSession.max_sessions || 1
                            }}x Sesi • {{ formatRupiah(activeSession.amount) }})
                        </p>
                        <p
                            v-else
                            class="mt-1 font-mono text-sm font-medium text-neutral-300"
                        >
                            TERKUNCI — Belum ada sesi yang diaktifkan
                        </p>
                    </div>
                </div>

                <button
                    v-if="activeSession"
                    type="button"
                    @click="deactivateKiosk"
                    class="shrink-0 border border-red-400/60 px-4 py-2 font-mono text-[10px] font-bold uppercase tracking-[0.16em] text-red-400 transition hover:bg-red-500 hover:text-white"
                >
                    Kunci Kiosk
                </button>
            </section>

            <!-- FORM BUAT SESI BARU -->
            <section class="border border-neutral-800 bg-[#090909] p-5 sm:p-6">
                <p
                    class="mb-4 font-mono text-[10px] uppercase tracking-[0.2em] text-neutral-400"
                >
                    Buat Sesi Pembayaran Cash Baru
                </p>

                <div class="flex flex-col gap-4 lg:flex-row lg:items-end">
                    <!-- PILIH JUMLAH SESI (1-3x) -->
                    <div class="w-full lg:w-44">
                        <label
                            class="mb-1.5 block font-mono text-[10px] uppercase tracking-[0.16em] text-neutral-500"
                        >
                            Jumlah Sesi (Maks 3)
                        </label>
                        <div
                            class="grid grid-cols-3 border border-neutral-700 bg-black"
                        >
                            <button
                                v-for="count in [1, 2, 3]"
                                :key="count"
                                type="button"
                                @click="selectMaxSessions(count)"
                                class="py-3 font-mono text-xs font-bold transition"
                                :class="
                                    form.max_sessions === count
                                        ? 'bg-white text-black'
                                        : 'text-neutral-400 hover:text-white'
                                "
                            >
                                {{ count }}x
                            </button>
                        </div>
                    </div>

                    <!-- INPUT NOMINAL -->
                    <div class="flex-1">
                        <label
                            class="mb-1.5 block font-mono text-[10px] uppercase tracking-[0.16em] text-neutral-500"
                        >
                            Nominal Pembayaran (Rp)
                        </label>
                        <input
                            v-model.number="form.amount"
                            type="number"
                            min="0"
                            class="w-full border border-neutral-700 bg-black px-4 py-3 font-mono text-sm text-white focus:border-white focus:outline-none"
                        />
                    </div>

                    <!-- TOMBOL AKSI -->
                    <div class="flex flex-col gap-2 sm:flex-row">
                        <button
                            type="button"
                            @click="createSession(false)"
                            :disabled="form.processing"
                            class="border border-neutral-600 px-4 py-3 font-mono text-[10px] font-bold uppercase tracking-[0.16em] text-neutral-200 transition hover:border-white hover:text-white disabled:opacity-40"
                        >
                            + Buat Standby
                        </button>
                        <button
                            type="button"
                            @click="createSession(true)"
                            :disabled="form.processing"
                            class="bg-white px-5 py-3 font-mono text-[10px] font-bold uppercase tracking-[0.16em] text-black transition hover:bg-neutral-200 active:scale-95 disabled:opacity-40"
                        >
                            {{
                                form.processing
                                    ? "MEMPROSES..."
                                    : "+ Buat & Aktifkan"
                            }}
                        </button>
                    </div>
                </div>

                <!-- ERROR VALIDASI -->
                <div
                    v-if="Object.keys(form.errors).length"
                    class="mt-3 space-y-1 font-mono text-[11px] text-red-400"
                >
                    <p v-for="(msg, key) in form.errors" :key="key">
                        - {{ msg }}
                    </p>
                </div>
            </section>

            <!-- DAFTAR SESI -->
            <section class="space-y-3">
                <div class="flex items-center justify-between">
                    <p
                        class="font-mono text-[10px] uppercase tracking-[0.2em] text-neutral-500"
                    >
                        Daftar Sesi Cash Terbaru
                    </p>
                    <span
                        class="font-mono text-[9px] uppercase tracking-[0.16em] text-neutral-600"
                    >
                        Auto-sync 5s
                    </span>
                </div>

                <div
                    class="divide-y divide-neutral-800 border border-neutral-800 bg-[#090909]"
                >
                    <div
                        v-for="item in sessions"
                        :key="item.id"
                        class="flex flex-col justify-between gap-4 px-5 py-4 sm:flex-row sm:items-center"
                    >
                        <div>
                            <div class="flex flex-wrap items-center gap-2.5">
                                <span
                                    class="font-mono text-sm font-bold tracking-widest text-white"
                                >
                                    {{ item.session_code }}
                                </span>
                                <span
                                    class="border border-neutral-700 px-2 py-0.5 font-mono text-[9px] font-bold uppercase tracking-[0.14em] text-neutral-300"
                                >
                                    {{ item.max_sessions || 1 }}x SESI
                                </span>
                                <span
                                    class="px-2 py-0.5 font-mono text-[9px] font-bold uppercase tracking-[0.14em]"
                                    :class="
                                        item.status === 'active'
                                            ? 'bg-emerald-500/20 text-emerald-400'
                                            : item.status === 'used'
                                              ? 'bg-neutral-800 text-neutral-400'
                                              : 'bg-amber-500/20 text-amber-400'
                                    "
                                >
                                    {{
                                        item.status === "active"
                                            ? "AKTIF DI KIOSK"
                                            : item.status === "used"
                                              ? "TERPAKAI"
                                              : "STANDBY"
                                    }}
                                </span>
                            </div>
                            <p class="mt-1 font-mono text-[11px] text-neutral-500">
                                {{ item.created_at }} •
                                {{ formatRupiah(item.amount) }}
                                <span v-if="item.paid_at">
                                    • Dipakai pukul {{ item.paid_at }}
                                </span>
                            </p>
                        </div>

                        <div class="flex items-center gap-2">
                            <!-- Jika STANDBY: bisa diaktifkan atau dihapus -->
                            <template v-if="item.status === 'standby'">
                                <button
                                    type="button"
                                    @click="activateSession(item.id)"
                                    class="border border-white bg-white px-3.5 py-1.5 font-mono text-[10px] font-bold uppercase tracking-[0.14em] text-black transition hover:bg-neutral-200"
                                >
                                    Aktifkan
                                </button>
                                <button
                                    type="button"
                                    @click="deleteSession(item.id)"
                                    class="border border-neutral-700 px-3 py-1.5 font-mono text-[10px] uppercase tracking-[0.14em] text-neutral-400 transition hover:border-red-500 hover:text-red-400"
                                >
                                    Hapus
                                </button>
                            </template>

                            <!-- Jika sedang AKTIF DI KIOSK: bisa dinonaktifkan -->
                            <button
                                v-else-if="item.status === 'active'"
                                type="button"
                                @click="deactivateKiosk"
                                class="border border-red-400/60 px-3.5 py-1.5 font-mono text-[10px] font-bold uppercase tracking-[0.14em] text-red-400 transition hover:bg-red-500 hover:text-white"
                            >
                                Nonaktifkan
                            </button>

                            <!-- Jika sudah TERPAKAI -->
                            <span
                                v-else
                                class="font-mono text-[10px] uppercase tracking-[0.14em] text-neutral-600"
                            >
                                Selesai ✓
                            </span>
                        </div>
                    </div>

                    <div
                        v-if="sessions.length === 0"
                        class="p-10 text-center font-mono text-xs text-neutral-500"
                    >
                        Belum ada sesi pembayaran cash. Buat sesi baru di atas
                        untuk memulai.
                    </div>
                </div>
            </section>
        </div>
    </div>
</template>