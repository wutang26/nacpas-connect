<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wifi_session_credentials', function (Blueprint $table) {
            $table->id();

            $table->foreignId('site_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('network_integration_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('wifi_session_id')
                ->unique()
                ->constrained()
                ->cascadeOnDelete();

            $table->string('username', 64)->unique();
            $table->text('password');

            $table->string('status', 20)->default('pending');

            $table->char('handoff_token_hash', 64)
                ->nullable()
                ->unique();

            $table->char('browser_session_hash', 64)->nullable();

            $table->timestamp('handoff_expires_at')->nullable();
            $table->timestamp('provisioned_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('revoked_at')->nullable();

            $table->timestamps();

            $table->index(['site_id', 'status']);
            $table->index(['network_integration_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wifi_session_credentials');
    }
};