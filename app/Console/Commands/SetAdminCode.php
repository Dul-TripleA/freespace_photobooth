<?php

namespace App\Console\Commands;

use App\Models\AccessCode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class SetAdminCode extends Command
{
    protected $signature = 'admin:set-code {type : admin atau transaction}';
    protected $description = 'Set atau ganti kode akses Admin / Transaksi (disimpan terenkripsi di database)';

    public function handle(): int
    {
        $type = strtolower((string) $this->argument('type'));

        if (!in_array($type, ['admin', 'transaction'], true)) {
            $this->error('Tipe harus "admin" atau "transaction".');
            return self::FAILURE;
        }

        $code = trim((string) $this->secret("Masukkan kode baru untuk [{$type}]"));
        $confirm = trim((string) $this->secret("Ulangi kode baru untuk [{$type}]"));

        if ($code === '' || $code !== $confirm) {
            $this->error('Kode kosong atau tidak cocok. Dibatalkan.');
            return self::FAILURE;
        }

        AccessCode::updateOrCreate(
            ['key' => $type],
            ['code_hash' => Hash::make($code)]
        );

        $this->info("Kode akses [{$type}] berhasil disimpan dalam bentuk hash.");
        return self::SUCCESS;
    }
}