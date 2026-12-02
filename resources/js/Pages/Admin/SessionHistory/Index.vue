<script setup>
import { Head, Link, router } from "@inertiajs/vue3";
import { ref } from "vue";
import { printCompositePhoto } from "@/Utils/printPhoto";

const props = defineProps({
    sessions: {
        type: Array,
        default: () => [],
    },
    filters: {
        type: Object,
        default: () => ({ search: "" }),
    },
});

const search = ref(props.filters?.search || "");
const printingId = ref(null);
const copiesMap = ref({});
const statusMessage = ref("");

const getCopies = (id) => copiesMap.value[id] || 1;
const setCopies = (id, count) => {
    copiesMap.value[id] = count;
};

const applySearch = () => {
    router.get(
        "/admin/session-history",
        { search: search.value },
        { preserveState: true, replace: true },
    );
};

const handleManualPrint = async (item) => {
    if (!item.composite_photo || printingId.value) return;

    printingId.value = item.id;
    statusMessage.value = "";

    try {
        const copies = getCopies(item.id);
        await printCompositePhoto(item.composite_photo, copies);
        statusMessage.value = `Sesi ${item.session_code} (${copies}x) berhasil dikirim ke printer.`;
    } catch (err) {
        console.error("Manual Print Error:", err);
        statusMessage.value = `Gagal mencetak sesi ${item.session_code}. Cek koneksi printer.`;
    } finally {
        setTimeout(() => {
            printingId.value = null;
        }, 2500);
    }
};
</script>

<template>
    <Head title="Riwayat Sesi & Print Manual - Admin SelfBooth" />

    <div
        class="min-h-screen bg-[#050505] px-4 py-6 font-sans text-white sm:px-6 sm:py-8 lg:px-10"
    >
        <div class="mx-auto max-w-5xl space-y-6">
            <!-- HEADER -->
            <header
                class="flex flex-col justify-between gap-4 border-b border-neutral-800 pb-6 sm:flex-row sm:items-end"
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
                        Riwayat <span class="text-neutral-500">Sesi</span>
                    </h1>
                    <p class="mt-1 font-mono text-xs text-neutral-400">
                        Cetak ulang foto secara manual jika terjadi kendala auto
                        silent print.
                    </p>
                </div>

                <!-- PENCARIAN KODE SESI -->
                <form
                    @submit.prevent="applySearch"
                    class="flex w-full gap-2 sm:w-auto"
                >
                    <input
                        v-model="search"
                        type="text"
                        placeholder="Cari kode sesi..."
                        class="w-full border border-neutral-700 bg-black px-3.5 py-2.5 font-mono text-xs text-white placeholder:text-neutral-600 focus:border-white focus:outline-none sm:w-56"
                    />
                    <button
                        type="submit"
                        class="border border-white bg-white px-4 py-2.5 font-mono text-[10px] font-bold uppercase tracking-[0.16em] text-black transition hover:bg-neutral-200"
                    >
                        Cari
                    </button>
                </form>
            </header>

            <!-- STATUS NOTIFIKASI PRINT -->
            <div
                v-if="statusMessage"
                class="border border-emerald-500/50 bg-emerald-500/10 px-4 py-3 font-mono text-xs text-emerald-300"
            >
                {{ statusMessage }}
            </div>

            <!-- DAFTAR SESI -->
            <section
                class="divide-y divide-neutral-800 border border-neutral-800 bg-[#090909]"
            >
                <div
                    v-for="item in sessions"
                    :key="item.id"
                    class="flex flex-col justify-between gap-4 p-4 sm:flex-row sm:items-center sm:px-5"
                >
                    <div class="flex items-center gap-4">
                        <!-- Thumbnail Foto Komposit -->
                        <div
                            class="flex h-20 w-14 shrink-0 items-center justify-center overflow-hidden border border-neutral-700 bg-black"
                        >
                            <img
                                v-if="item.composite_photo"
                                :src="item.composite_photo"
                                :alt="item.session_code"
                                class="h-full w-full object-contain"
                            />
                            <span
                                v-else
                                class="font-mono text-[8px] uppercase text-neutral-600"
                            >
                                NO IMG
                            </span>
                        </div>

                        <!-- Info Sesi -->
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <span
                                    class="font-mono text-sm font-bold tracking-widest text-white"
                                >
                                    {{ item.session_code }}
                                </span>
                                <span
                                    class="border border-neutral-700 px-2 py-0.5 font-mono text-[9px] uppercase tracking-[0.14em] text-neutral-300"
                                >
                                    {{ item.payment_method }}
                                </span>
                            </div>
                            <p class="mt-1 font-mono text-[11px] text-neutral-400">
                                Frame: {{ item.frame_name }} • {{ item.created_at }}
                            </p>
                            <div class="mt-1.5 flex items-center gap-3">
                                <a
                                    :href="item.gallery_url"
                                    target="_blank"
                                    class="font-mono text-[10px] uppercase tracking-[0.14em] text-neutral-400 underline underline-offset-4 hover:text-white"
                                >
                                    Buka Galeri ↗
                                </a>
                            </div>
                        </div>
                    </div>

                    <!-- Kontrol Print Manual -->
                    <div class="flex shrink-0 items-center gap-2">
                        <template v-if="item.composite_photo">
                            <div
                                class="flex border border-neutral-700 bg-black font-mono text-[10px]"
                            >
                                <button
                                    v-for="qty in [1, 2]"
                                    :key="qty"
                                    type="button"
                                    @click="setCopies(item.id, qty)"
                                    class="px-2.5 py-2 font-bold transition"
                                    :class="
                                        getCopies(item.id) === qty
                                            ? 'bg-white text-black'
                                            : 'text-neutral-400 hover:text-white'
                                    "
                                >
                                    {{ qty }}x
                                </button>
                            </div>

                            <button
                                type="button"
                                @click="handleManualPrint(item)"
                                :disabled="printingId !== null"
                                class="border border-white bg-white px-4 py-2 font-mono text-[10px] font-bold uppercase tracking-[0.16em] text-black transition hover:bg-neutral-200 active:scale-95 disabled:cursor-not-allowed disabled:opacity-40"
                            >
                                {{
                                    printingId === item.id
                                        ? "MENCETAK..."
                                        : "PRINT MANUAL"
                                }}
                            </button>
                        </template>

                        <span
                            v-else
                            class="border border-neutral-800 px-3 py-2 font-mono text-[10px] uppercase tracking-[0.14em] text-neutral-600"
                        >
                            Belum Ada Foto
                        </span>
                    </div>
                </div>

                <div
                    v-if="sessions.length === 0"
                    class="p-10 text-center font-mono text-xs text-neutral-500"
                >
                    Belum ada riwayat sesi foto yang ditemukan.
                </div>
            </section>
        </div>
    </div>
</template>