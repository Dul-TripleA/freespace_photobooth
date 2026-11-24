<script setup>
import { Head, Link, useForm } from "@inertiajs/vue3";
import { ref, computed } from "vue";

const props = defineProps({
    mode: {
        type: String,
        default: "admin", // 'admin' | 'transaction'
    },
    submitUrl: {
        type: String,
        required: true,
    },
    backUrl: {
        type: String,
        default: "/",
    },
    backLabel: {
        type: String,
        default: "← Kembali",
    },
});

const showCode = ref(false);

const form = useForm({
    code: "",
});

const isTransaction = computed(() => props.mode === "transaction");

const submit = () => {
    if (!form.code || form.processing) return;
    form.post(props.submitUrl, {
        onError: () => {
            form.code = "";
        },
    });
};
</script>

<template>
    <Head
        :title="
            isTransaction
                ? 'Akses Transaksi - Admin SelfBooth'
                : 'Akses Admin - SelfBooth'
        "
    />

    <div
        class="flex min-h-screen items-center justify-center bg-[#050505] px-4 py-8 font-sans text-white"
    >
        <div
            class="w-full max-w-md border bg-[#090909] p-6 sm:p-8"
            :class="
                isTransaction ? 'border-amber-500/40' : 'border-neutral-800'
            "
        >
            <!-- Top nav -->
            <div class="mb-6 flex items-center justify-between">
                <Link
                    :href="backUrl"
                    class="font-mono text-[10px] uppercase tracking-[0.2em] text-neutral-400 transition hover:text-white"
                >
                    {{ backLabel }}
                </Link>
                <span
                    class="border px-2 py-0.5 font-mono text-[9px] font-bold uppercase tracking-[0.16em]"
                    :class="
                        isTransaction
                            ? 'border-amber-500/50 bg-amber-500/10 text-amber-400'
                            : 'border-neutral-700 bg-neutral-900 text-neutral-300'
                    "
                >
                    {{ isTransaction ? "RESTRICTED" : "ADMIN GATE" }}
                </span>
            </div>

            <!-- Heading -->
            <h1 class="text-2xl font-medium uppercase tracking-[-0.03em] sm:text-3xl">
                <template v-if="isTransaction">
                    Akses <span class="text-amber-400">Transaksi</span>
                </template>
                <template v-else>
                    Admin <span class="text-neutral-500">Access</span>
                </template>
            </h1>
            <p class="mt-2 font-mono text-xs leading-relaxed text-neutral-400">
                {{
                    isTransaction
                        ? "Masukkan kode khusus laporan transaksi untuk melihat data pembayaran dan omzet."
                        : "Masukkan kode akses operator untuk membuka Control Center."
                }}
            </p>

            <!-- Form Kode -->
            <form @submit.prevent="submit" class="mt-6 space-y-4">
                <div>
                    <label
                        for="access-code"
                        class="mb-2 block font-mono text-[10px] uppercase tracking-[0.18em] text-neutral-500"
                    >
                        {{
                            isTransaction
                                ? "Kode Akses Transaksi"
                                : "Kode Akses Admin"
                        }}
                    </label>
                    <div class="relative">
                        <input
                            id="access-code"
                            v-model="form.code"
                            :type="showCode ? 'text' : 'password'"
                            autocomplete="off"
                            autofocus
                            placeholder="••••••••"
                            class="w-full border border-neutral-700 bg-black px-4 py-3.5 pr-16 text-center font-mono text-lg tracking-[0.35em] text-white placeholder:tracking-[0.2em] placeholder:text-neutral-700 focus:border-white focus:outline-none"
                        />
                        <button
                            type="button"
                            @click="showCode = !showCode"
                            class="absolute right-3 top-1/2 -translate-y-1/2 font-mono text-[9px] uppercase tracking-[0.14em] text-neutral-500 hover:text-white"
                        >
                            {{ showCode ? "HIDE" : "SHOW" }}
                        </button>
                    </div>

                    <p
                        v-if="form.errors.code"
                        class="mt-2 font-mono text-[11px] text-red-400"
                    >
                        — {{ form.errors.code }}
                    </p>
                </div>

                <button
                    type="submit"
                    :disabled="form.processing || !form.code"
                    class="w-full py-3.5 font-mono text-xs font-bold uppercase tracking-[0.2em] transition active:scale-[0.99] disabled:cursor-not-allowed disabled:opacity-35"
                    :class="
                        isTransaction
                            ? 'bg-amber-400 text-black hover:bg-amber-300'
                            : 'bg-white text-black hover:bg-neutral-200'
                    "
                >
                    {{ form.processing ? "MEMVERIFIKASI..." : "BUKA AKSES →" }}
                </button>
            </form>
        </div>
    </div>
</template>