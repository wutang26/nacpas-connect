<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wifi_sessions', function (Blueprint $table) {
            $table->timestamp('provisioning_expires_at')
                ->nullable()
                ->after('expires_at')
                ->index();
        });
    }

    public function down(): void
    {
        Schema::table('wifi_sessions', function (Blueprint $table) {
            $table->dropIndex(['provisioning_expires_at']);
            $table->dropColumn('provisioning_expires_at');
        });
    }
};
