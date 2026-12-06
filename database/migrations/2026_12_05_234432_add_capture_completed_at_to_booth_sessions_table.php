<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // database/migrations/xxxx_add_capture_completed_at_to_booth_sessions_table.php
    public function up(): void
    {
        Schema::table('booth_sessions', function (Blueprint $table) {
            $table->timestamp('capture_completed_at')->nullable()->after('frame_id');
        });
    }

    public function down(): void
    {
        Schema::table('booth_sessions', function (Blueprint $table) {
            $table->dropColumn('capture_completed_at');
        });
    }
};
