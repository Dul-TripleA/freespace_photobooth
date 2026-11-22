<script setup>
import { Head, Link, router } from "@inertiajs/vue3";
import { reactive, computed } from "vue";

const props = defineProps({
    transactions: Object,
    summary: Object,
    topFrames: Array,
    filters: Object,
});

const filterForm = reactive({
    search: props.filters.search || "",
    method: props.filters.method || "all",
    status: props.filters.status || "all",
    start_date: props.filters.start_date || "",
    end_date: props.filters.end_date || "",
});

const applyFilters = () => {
    router.get("/admin/transactions", filterForm, {
        preserveState: true,
        replace: true,
    });
};

const resetFilters = () => {
    filterForm.search = "";
    filterForm.method = "all";
    filterForm.status = "all";
    applyFilters();
};

const exportUrl = computed(() => {
    const params = new URLSearchParams(filterForm).toString();
    return `/admin/transactions/export?${params}`;
});

const formatRupiah = (val) => {
    return "Rp " + Number(val || 0).toLocaleString("id-ID");
};
</script>

<template>
    <Head title="Laporan Transaksi - Admin SelfBooth" />

    <div class="min-h-screen bg-[#050505] px-4 py-6 font-sans text-white sm:px-6 sm:py-8 lg:px-10">
        <div class="mx-auto max-w-[1600px] space-y-6">
            <!-- HEADER -->
            <header class="flex flex-col gap-4 border-b border-neutral-800 pb-6 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <Link href="/admin" class="inline-flex items-center gap-2 font-mono text-[10px] uppercase tracking-[0.2em] text-neutral-400 hover:text-white">
                        ← Kembali ke Control Center
                    </Link>
                    <h1 class="mt-3 text-3xl font-medium uppercase tracking-[-0.04em] sm:text-4xl">
                        Transactions <span class="text-neutral-500">&amp; Reports</span>
                    </h1>
                </div>

                <a
                    :href="exportUrl"
                    class="inline-flex items-center justify-center gap-3 border border-white bg-white px-5 py-3 font-mono text-[10px] font-bold uppercase tracking-[0.18em] text-black transition hover:bg-neutral-200"
                >
                    <span>Export CSV (Excel)</span>
                    <span>↓</span>
                </a>
            </header>

            <!-- KPI SUMMARY CARDS -->
            <section class="grid grid-cols-2 gap-3 lg:grid-cols-5">
                <div class="border border-neutral-800 bg-[#090909] p-4 sm:p-5">
                    <p class="font-mono text-[9px] uppercase tracking-[0.18em] text-neutral-500">Omzet QRIS (Paid)</p>
                    <p class="mt-2 font-mono text-xl font-semibold text-emerald-400 sm:text-2xl">
                        {{ formatRupiah(summary.total_qris_revenue) }}
                    </p>
                </div>
                <div class="border border-neutral-800 bg-[#090909] p-4 sm:p-5">
                    <p class="font-mono text-[9px] uppercase tracking-[0.18em] text-neutral-500">Total Sesi Sukses</p>
                    <p class="mt-2 font-mono text-xl font-semibold text-white sm:text-2xl">
                        {{ summary.paid_sessions }}
                        <span class="text-xs font-normal text-neutral-500">/ {{ summary.total_sessions }}</span>
                    </p>
                </div>
                <div class="border border-neutral-800 bg-[#090909] p-4 sm:p-5">
                    <p class="font-mono text-[9px] uppercase tracking-[0.18em] text-neutral-500">Online / QRIS</p>
                    <p class="mt-2 font-mono text-xl font-semibold text-white sm:text-2xl">{{ summary.online_count }}</p>
                </div>
                <div class="border border-neutral-800 bg-[#090909] p-4 sm:p-5">
                    <p class="font-mono text-[9px] uppercase tracking-[0.18em] text-neutral-500">Cashless (Kode)</p>
                    <p class="mt-2 font-mono text-xl font-semibold text-white sm:text-2xl">{{ summary.cashless_count }}</p>
                </div>
                <div class="col-span-2 border border-neutral-800 bg-[#090909] p-4 sm:p-5 lg:col-span-1">
                    <p class="font-mono text-[9px] uppercase tracking-[0.18em] text-neutral-500">Voucher Event</p>
                    <p class="mt-2 font-mono text-xl font-semibold text-white sm:text-2xl">{{ summary.voucher_count }}</p>
                </div>
            </section>

            <!-- TOP FRAMES -->
            <section v-if="topFrames.length" class="flex flex-wrap items-center gap-3 border border-neutral-800 bg-[#090909] px-4 py-3">
                <span class="font-mono text-[10px] uppercase tracking-[0.18em] text-neutral-500">Top Frames:</span>
                <span
                    v-for="(frame, idx) in topFrames"
                    :key="idx"
                    class="border border-neutral-700 bg-black px-3 py-1 font-mono text-[10px] text-neutral-200"
                >
                    #{{ idx + 1 }} {{ frame.name }} <strong class="ml-1 text-white">({{ frame.total }}x)</strong>
                </span>
            </section>

            <!-- FILTER BAR -->
            <form @submit.prevent="applyFilters" class="grid grid-cols-1 gap-3 border border-neutral-800 bg-[#090909] p-4 sm:grid-cols-2 lg:grid-cols-6">
                <div>
                    <label class="mb-1 block font-mono text-[9px] uppercase tracking-[0.16em] text-neutral-500">Dari Tanggal</label>
                    <input v-model="filterForm.start_date" type="date" class="w-full border border-neutral-700 bg-black px-3 py-2 font-mono text-xs text-white focus:border-white focus:outline-none" />
                </div>
                <div>
                    <label class="mb-1 block font-mono text-[9px] uppercase tracking-[0.16em] text-neutral-500">Sampai Tanggal</label>
                    <input v-model="filterForm.end_date" type="date" class="w-full border border-neutral-700 bg-black px-3 py-2 font-mono text-xs text-white focus:border-white focus:outline-none" />
                </div>
                <div>
                    <label class="mb-1 block font-mono text-[9px] uppercase tracking-[0.16em] text-neutral-500">Metode</label>
                    <select v-model="filterForm.method" class="w-full border border-neutral-700 bg-black px-3 py-2 font-mono text-xs text-white focus:border-white focus:outline-none">
                        <option value="all">SEMUA METODE</option>
                        <option value="online">ONLINE / QRIS</option>
                        <option value="cashless">CASHLESS</option>
                        <option value="voucher">VOUCHER</option>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block font-mono text-[9px] uppercase tracking-[0.16em] text-neutral-500">Status</label>
                    <select v-model="filterForm.status" class="w-full border border-neutral-700 bg-black px-3 py-2 font-mono text-xs text-white focus:border-white focus:outline-none">
                        <option value="all">SEMUA STATUS</option>
                        <option value="paid">PAID</option>
                        <option value="pending">PENDING</option>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block font-mono text-[9px] uppercase tracking-[0.16em] text-neutral-500">Cari Kode / Invoice</label>
                    <input v-model="filterForm.search" type="text" placeholder="CSH- / QR-..." class="w-full border border-neutral-700 bg-black px-3 py-2 font-mono text-xs uppercase text-white placeholder:text-neutral-600 focus:border-white focus:outline-none" />
                </div>
                <div class="flex items-end gap-2">
                    <button type="submit" class="flex-1 bg-white py-2 font-mono text-[10px] font-bold uppercase tracking-[0.16em] text-black hover:bg-neutral-200">
                        FILTER
                    </button>
                    <button type="button" @click="resetFilters" class="border border-neutral-700 px-3 py-2 font-mono text-[10px] uppercase text-neutral-400 hover:border-white hover:text-white">
                        RESET
                    </button>
                </div>
            </form>

            <!-- TABEL TRANSAKSI -->
            <div class="overflow-x-auto border border-neutral-800 bg-[#090909]">
                <table class="w-full border-collapse text-left font-mono text-xs">
                    <thead>
                        <tr class="border-b border-neutral-800 bg-black text-[10px] uppercase tracking-[0.16em] text-neutral-500">
                            <th class="px-4 py-3.5">Waktu</th>
                            <th class="px-4 py-3.5">Kode Sesi / Invoice</th>
                            <th class="px-4 py-3.5">Metode</th>
                            <th class="px-4 py-3.5">Frame</th>
                            <th class="px-4 py-3.5">Nominal</th>
                            <th class="px-4 py-3.5">Status</th>
                            <th class="px-4 py-3.5 text-right">Galeri</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-800/80">
                        <tr v-for="item in transactions.data" :key="item.id" class="hover:bg-neutral-900/60">
                            <td class="whitespace-nowrap px-4 py-3.5 text-neutral-300">{{ item.created_at }}</td>
                            <td class="whitespace-nowrap px-4 py-3.5">
                                <div class="font-semibold text-white">{{ item.session_code }}</div>
                                <div v-if="item.invoice_number" class="text-[10px] text-neutral-500">{{ item.invoice_number }}</div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3.5 uppercase text-neutral-300">{{ item.payment_method }}</td>
                            <td class="px-4 py-3.5 text-neutral-300">{{ item.frame_name }}</td>
                            <td class="whitespace-nowrap px-4 py-3.5 text-white">
                                {{ item.amount > 0 ? formatRupiah(item.amount) : '-' }}
                            </td>
                            <td class="whitespace-nowrap px-4 py-3.5">
                                <span
                                    class="px-2 py-0.5 text-[10px] font-bold uppercase tracking-[0.14em]"
                                    :class="item.payment_status === 'paid' ? 'bg-emerald-500/15 text-emerald-400' : 'bg-amber-500/15 text-amber-400'"
                                >
                                    {{ item.payment_status }}
                                </span>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3.5 text-right">
                                <a
                                    :href="item.gallery_url"
                                    target="_blank"
                                    class="border border-neutral-700 px-2.5 py-1 text-[10px] uppercase tracking-[0.12em] text-neutral-300 hover:border-white hover:bg-white hover:text-black"
                                >
                                    Buka ↗
                                </a>
                            </td>
                        </tr>
                        <tr v-if="transactions.data.length === 0">
                            <td colspan="7" class="px-4 py-12 text-center text-neutral-500">
                                Tidak ada data transaksi pada rentang filter ini.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- PAGINATION -->
            <div v-if="transactions.links && transactions.links.length > 3" class="flex flex-wrap justify-end gap-1.5 font-mono text-xs">
                <template v-for="(link, index) in transactions.links" :key="index">
                    <Link
                        v-if="link.url"
                        :href="link.url"
                        v-html="link.label"
                        class="border px-3 py-1.5 transition"
                        :class="link.active ? 'border-white bg-white font-bold text-black' : 'border-neutral-800 text-neutral-400 hover:border-white hover:text-white'"
                    />
                    <span v-else v-html="link.label" class="border border-neutral-900 px-3 py-1.5 text-neutral-700" />
                </template>
            </div>
        </div>
    </div>
</template>