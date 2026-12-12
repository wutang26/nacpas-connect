<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('network_integrations', function (Blueprint $table) {
            $table->foreignId('router_device_id')
                ->nullable()
                ->after('site_id')
                ->constrained('devices')
                ->nullOnDelete();

            $table->unique(
                'router_device_id',
                'network_integrations_router_device_unique'
            );

            // MikroTik initiates HTTPS requests to Laravel.
            // Omada still requires its controller URL.
            $table->text('controller_url')
                ->nullable()
                ->change();
        });
    }

    public function down(): void
    {
        if (
            Schema::hasColumn('network_integrations', 'controller_url') &&
            \Illuminate\Support\Facades\DB::table('network_integrations')
                ->whereNull('controller_url')
                ->exists()
        ) {
            throw new RuntimeException(
                'Cannot rollback while an integration has a null controller_url.'
            );
        }

        Schema::table('network_integrations', function (Blueprint $table) {
            $table->dropUnique(
                'network_integrations_router_device_unique'
            );

            $table->dropConstrainedForeignId('router_device_id');

            $table->text('controller_url')
                ->nullable(false)
                ->change();
        });
    }
};
