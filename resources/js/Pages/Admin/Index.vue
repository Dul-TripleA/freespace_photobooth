<script setup>
import { Head, Link, router } from "@inertiajs/vue3";

const props = defineProps({
    stats: Object,
});
</script>

<template>

    <Head title="Control Center - Admin SelfBooth" />

    <div
        class="relative min-h-screen overflow-hidden bg-[#050505] px-4 py-6 font-sans text-white sm:px-6 sm:py-8 lg:px-10">
        <!-- Editorial background grid -->
        <div class="pointer-events-none fixed inset-0 opacity-[0.035]"
            style="background-image: linear-gradient(to right, #ffffff 1px, transparent 1px), linear-gradient(to bottom, #ffffff 1px, transparent 1px); background-size: 100px 100px;">
        </div>

        <div class="relative z-10 mx-auto w-full max-w-[1600px] flex flex-col min-h-[calc(100vh-6rem)]">
            <!-- HEADER -->
            <header
                class="flex flex-col justify-between gap-6 border-b border-neutral-800 pb-6 sm:flex-row sm:items-end">
                <!-- KIRI: Judul -->
                <div>
                    <div class="flex items-center gap-2">
                        <span class="h-2 w-2 bg-white"></span>
                        <span class="h-2 w-2 bg-neutral-500"></span>
                        <span class="h-2 w-2 bg-neutral-700"></span>
                        <span class="ml-2 font-mono text-[10px] uppercase tracking-[0.22em] text-neutral-400">
                            SELFBOOTH / ADMINISTRATION
                        </span>
                    </div>

                    <p class="mt-3 font-mono text-xs italic tracking-[0.12em] text-neutral-500">
                        00 — System Overview
                    </p>

                    <h1 class="mt-1 text-4xl font-medium uppercase tracking-[-0.04em] text-white sm:text-5xl">
                        CONTROL <span class="text-neutral-500">CENTER</span>
                    </h1>
                </div>

                <div class="flex shrink-0 flex-wrap items-center gap-3">
                    <Link href="/admin/session-history"
                        class="inline-flex h-11 items-center justify-center gap-2 border border-neutral-600 bg-neutral-900 px-5 font-mono text-[11px] font-bold uppercase tracking-[0.18em] text-white transition hover:border-white hover:bg-white hover:text-black active:scale-95">
                        <span>RIWAYAT SESI</span>
                    </Link>

                    <Link href="/"
                        class="inline-flex h-11 items-center justify-center gap-2.5 bg-white px-5 font-mono text-[11px] font-bold uppercase tracking-[0.18em] text-black transition hover:bg-neutral-200 active:scale-95">
                        <span>BUKA KIOSK</span>
                        <span class="text-sm leading-none">↗</span>
                    </Link>

                    <button type="button" @click="router.post('/admin/logout')"
                        class="inline-flex h-11 items-center justify-center border border-red-500/60 bg-red-500/5 px-5 font-mono text-[11px] font-bold uppercase tracking-[0.18em] text-red-400 transition hover:border-red-500 hover:bg-red-500 hover:text-white active:scale-95">
                        KUNCI ADMIN
                    </button>
                </div>
            </header>

            <!-- MAIN MENU GRID (BRUTALIST BENTO BOX) -->
            <main class="flex-grow flex flex-col justify-center py-8 gap-6">
                <!-- RINGKASAN HARI INI -->
                <div
                    class="grid grid-cols-1 sm:grid-cols-3 border border-neutral-800 bg-[#090909]/60 divide-y sm:divide-y-0 sm:divide-x divide-neutral-800">
                    <div class="p-5 sm:p-6">
                        <p class="font-mono text-[9px] uppercase tracking-[0.2em] text-neutral-500">Sesi Sukses Hari Ini
                        </p>
                        <p class="mt-2 font-mono text-2xl sm:text-3xl font-medium text-white">
                            {{ stats.today_sessions ?? 0 }} <span class="text-xs text-neutral-500">SESI</span>
                        </p>
                    </div>
                    <div class="p-5 sm:p-6">
                        <p class="font-mono text-[9px] uppercase tracking-[0.2em] text-neutral-500">Omzet QRIS Hari Ini
                        </p>
                        <p class="mt-2 font-mono text-2xl sm:text-3xl font-medium text-emerald-400">
                            Rp {{ Number(stats.today_qris_revenue ?? 0).toLocaleString('id-ID') }}
                        </p>
                    </div>
                    <div class="p-5 sm:p-6">
                        <p class="font-mono text-[9px] uppercase tracking-[0.2em] text-neutral-500">Total Sesi
                            Keseluruhan</p>
                        <p class="mt-2 font-mono text-2xl sm:text-3xl font-medium text-white">
                            {{ stats.total_sessions ?? 0 }} <span class="text-xs text-neutral-500">PAID</span>
                        </p>
                    </div>
                </div>

                <!-- 2x2 BENTO GRID -->
                <div
                    class="grid grid-cols-1 md:grid-cols-2 border-t border-l border-neutral-800 bg-[#090909]/40 backdrop-blur-sm shadow-[0_20px_70px_rgba(0,0,0,0.4)]">
                    <!-- MENU 1: FRAME MANAGEMENT -->
                    <Link href="/admin/frames"
                        class="group relative flex flex-col border-r border-b border-neutral-800 p-8 sm:p-10 min-h-[260px] transition-colors hover:bg-neutral-900/80">
                        <div class="flex justify-between items-start mb-10">
                            <span
                                class="font-mono text-[9px] uppercase tracking-[0.24em] text-neutral-500 group-hover:text-white transition-colors">01
                                / Studio Config</span>
                            <span
                                class="border border-neutral-700 bg-[#050505] px-3 py-1 font-mono text-[10px] text-neutral-400 group-hover:border-white group-hover:text-white transition-colors">
                                {{ stats.frames_count }} ITEMS
                            </span>
                        </div>
                        <div class="mt-auto">
                            <h2 class="text-2xl sm:text-3xl font-normal uppercase tracking-tight mb-3">Frame Assets</h2>
                            <p
                                class="font-mono text-xs text-neutral-500 leading-relaxed max-w-sm mb-6 group-hover:text-neutral-400 transition-colors">
                                Kelola template PNG transparan, atur tata letak koordinat pose kamera, dan unduh layout
                                panduan.
                            </p>
                            <div
                                class="inline-flex items-center justify-between w-full border-t border-neutral-800 pt-5 group-hover:border-neutral-600 transition-colors">
                                <span class="font-mono text-[10px] uppercase tracking-[0.2em] font-bold">MANAGE
                                    FRAMES</span>
                                <span
                                    class="text-2xl font-light group-hover:translate-x-2 transition-transform">→</span>
                            </div>
                        </div>
                    </Link>

                    <!-- MENU 2: VOUCHER & ACCESS -->
                    <Link href="/admin/vouchers"
                        class="group relative flex flex-col border-r border-b border-neutral-800 p-8 sm:p-10 min-h-[260px] transition-colors hover:bg-neutral-900/80">
                        <div class="flex justify-between items-start mb-10">
                            <span
                                class="font-mono text-[9px] uppercase tracking-[0.24em] text-neutral-500 group-hover:text-white transition-colors">02
                                / Access Control</span>
                            <span
                                class="border border-neutral-700 bg-[#050505] px-3 py-1 font-mono text-[10px] text-neutral-400 group-hover:border-white group-hover:text-white transition-colors">
                                {{ stats.vouchers_count }} ACTIVE
                            </span>
                        </div>
                        <div class="mt-auto">
                            <h2 class="text-2xl sm:text-3xl font-normal uppercase tracking-tight mb-3">Event Vouchers
                            </h2>
                            <p
                                class="font-mono text-xs text-neutral-500 leading-relaxed max-w-sm mb-6 group-hover:text-neutral-400 transition-colors">
                                Generate kode unik untuk event private, atur kuota pemakaian, dan tautkan ke frame
                                eksklusif.
                            </p>
                            <div
                                class="inline-flex items-center justify-between w-full border-t border-neutral-800 pt-5 group-hover:border-neutral-600 transition-colors">
                                <span class="font-mono text-[10px] uppercase tracking-[0.2em] font-bold">MANAGE
                                    VOUCHERS</span>
                                <span
                                    class="text-2xl font-light group-hover:translate-x-2 transition-transform">→</span>
                            </div>
                        </div>
                    </Link>

                    <!-- MENU 3: CASHLESS ONE-TIME CODES -->
                    <Link href="/admin/cashless-codes"
                        class="group relative flex flex-col border-r border-b border-neutral-800 p-8 sm:p-10 min-h-[260px] transition-colors hover:bg-neutral-900/80">
                        <div class="flex justify-between items-start mb-10">
                            <span
                                class="font-mono text-[9px] uppercase tracking-[0.24em] text-neutral-500 group-hover:text-white transition-colors">03
                                / Cashless Access</span>
                            <span
                                class="border border-neutral-700 bg-[#050505] px-3 py-1 font-mono text-[10px] text-neutral-400 group-hover:border-white group-hover:text-white transition-colors">
                                {{ stats.cashless_codes_count ?? 0 }} READY
                            </span>
                        </div>
                        <div class="mt-auto">
                            <h2 class="text-2xl sm:text-3xl font-normal uppercase tracking-tight mb-3">Cashless Codes
                            </h2>
                            <p
                                class="font-mono text-xs text-neutral-500 leading-relaxed max-w-sm mb-6 group-hover:text-neutral-400 transition-colors">
                                Buat kode unik sekali pakai (one-time code) untuk pengunjung yang membayar tunai lewat
                                operator.
                            </p>
                            <div
                                class="inline-flex items-center justify-between w-full border-t border-neutral-800 pt-5 group-hover:border-neutral-600 transition-colors">
                                <span class="font-mono text-[10px] uppercase tracking-[0.2em] font-bold">GENERATE
                                    CODES</span>
                                <span
                                    class="text-2xl font-light group-hover:translate-x-2 transition-transform">→</span>
                            </div>
                        </div>
                    </Link>

                    <!-- MENU 4: TRANSACTIONS & REPORTS -->
                    <Link href="/admin/transactions"
                        class="group relative flex flex-col border-r border-b border-neutral-800 p-8 sm:p-10 min-h-[260px] transition-colors hover:bg-neutral-900/80">
                        <div class="flex justify-between items-start mb-10">
                            <span
                                class="font-mono text-[9px] uppercase tracking-[0.24em] text-neutral-500 group-hover:text-white transition-colors">04
                                / Analytics & Logs</span>
                            <span
                                class="border border-neutral-700 bg-[#050505] px-3 py-1 font-mono text-[10px] text-emerald-400 group-hover:border-white transition-colors">
                                {{ stats.total_sessions ?? 0 }} LOGS
                            </span>
                        </div>
                        <div class="mt-auto">
                            <h2 class="text-2xl sm:text-3xl font-normal uppercase tracking-tight mb-3">Transactions</h2>
                            <p
                                class="font-mono text-xs text-neutral-500 leading-relaxed max-w-sm mb-6 group-hover:text-neutral-400 transition-colors">
                                Pantau riwayat sesi foto, rekap omzet QRIS, pemakaian voucher/cashless, dan ekspor
                                laporan ke CSV.
                            </p>
                            <div
                                class="inline-flex items-center justify-between w-full border-t border-neutral-800 pt-5 group-hover:border-neutral-600 transition-colors">
                                <span class="font-mono text-[10px] uppercase tracking-[0.2em] font-bold">VIEW
                                    REPORTS</span>
                                <span
                                    class="text-2xl font-light group-hover:translate-x-2 transition-transform">→</span>
                            </div>
                        </div>
                    </Link>
                </div>
            </main>

            <!-- FOOTER -->
            <footer
                class="flex flex-col gap-2 border-t border-neutral-800 pt-5 sm:flex-row sm:items-center sm:justify-between shrink-0">
                <span class="font-mono text-[9px] uppercase tracking-[0.2em] text-neutral-600">System Status: <span
                        class="text-green-500">ONLINE</span></span>
                <span class="font-mono text-[9px] uppercase tracking-[0.2em] text-neutral-600">SelfBooth Engine
                    v1.0.0</span>
            </footer>
        </div>
    </div>
</template>