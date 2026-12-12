<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wifi_portal_contexts', function (Blueprint $table) {
            // Existing portal contexts remain Omada by default.
            $table->string('provider', 50)
                ->default('omada')
                ->after('wifi_session_id');

            $table->foreignId('network_integration_id')
                ->nullable()
                ->after('provider')
                ->constrained('network_integrations')
                ->nullOnDelete();

            $table->foreignId('device_id')
                ->nullable()
                ->after('network_integration_id')
                ->constrained('devices')
                ->nullOnDelete();

            // Opaque HotSpot session identifier supplied by the router.
            $table->string('router_session_id', 191)
                ->nullable()
                ->after('device_id');

            $table->timestamp('identity_verified_at')
                ->nullable()
                ->after('router_session_id');

            $table->index(
                ['network_integration_id', 'provider'],
                'wifi_portal_contexts_integration_provider_index'
            );

            $table->index(
                'router_session_id',
                'wifi_portal_contexts_router_session_index'
            );
        });

        /*
         * Backfill existing contexts to their site's Omada integration.
         * The unique (site_id, provider) constraint guarantees at most
         * one matching Omada integration per site.
         */
        DB::table('wifi_portal_contexts')
            ->select('id', 'site_id')
            ->orderBy('id')
            ->chunkById(200, function ($contexts) {
                $siteIds = $contexts->pluck('site_id')->unique()->values();

                $integrationIds = DB::table('network_integrations')
                    ->whereIn('site_id', $siteIds)
                    ->where('provider', 'omada')
                    ->pluck('id', 'site_id');

                foreach ($contexts as $context) {
                    $integrationId = $integrationIds->get($context->site_id);

                    if ($integrationId) {
                        DB::table('wifi_portal_contexts')
                            ->where('id', $context->id)
                            ->whereNull('network_integration_id')
                            ->update([
                                'network_integration_id' => $integrationId,
                            ]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('wifi_portal_contexts', function (Blueprint $table) {
            $table->dropIndex(
                'wifi_portal_contexts_integration_provider_index'
            );

            $table->dropIndex(
                'wifi_portal_contexts_router_session_index'
            );

            $table->dropConstrainedForeignId('device_id');
            $table->dropConstrainedForeignId('network_integration_id');

            $table->dropColumn([
                'provider',
                'router_session_id',
                'identity_verified_at',
            ]);
        });
    }
};
