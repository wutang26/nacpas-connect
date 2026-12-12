<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('network_commands', function (Blueprint $table) {
            $table->string('claim_token', 64)
                ->nullable()
                ->unique('network_commands_claim_token_unique');

            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('claim_expires_at')->nullable();

            $table->index(
                ['status', 'claim_expires_at'],
                'network_commands_status_claim_expiry_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('network_commands', function (Blueprint $table) {
            $table->dropIndex(
                'network_commands_status_claim_expiry_index'
            );

            $table->dropUnique(
                'network_commands_claim_token_unique'
            );

            $table->dropColumn([
                'claim_token',
                'claimed_at',
                'claim_expires_at',
            ]);
        });
    }
};
