<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booth_sessions', function (Blueprint $table) {
            $table->unsignedTinyInteger('max_sessions')->default(1)->after('amount');
            $table->unsignedTinyInteger('session_number')->default(1)->after('max_sessions');
            $table->unsignedTinyInteger('remaining_sessions')->default(0)->after('session_number');
        });
    }

    public function down(): void
    {
        Schema::table('booth_sessions', function (Blueprint $table) {
            $table->dropColumn(['max_sessions', 'session_number', 'remaining_sessions']);
        });
    }
};