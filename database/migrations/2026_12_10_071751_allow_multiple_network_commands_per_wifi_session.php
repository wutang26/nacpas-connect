<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('network_commands', function (Blueprint $table) {
            $table->dropUnique('network_commands_session_type_unique');

            $table->index(
                ['wifi_session_id', 'command_type', 'created_at'],
                'network_commands_session_type_created_index'
            );
        });
    }

    public function down(): void
    {
        $hasDuplicates = DB::table('network_commands')
            ->select('wifi_session_id', 'command_type')
            ->whereNotNull('wifi_session_id')
            ->groupBy('wifi_session_id', 'command_type')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasDuplicates) {
            throw new RuntimeException(
                'Cannot restore the unique session/type index because duplicate commands exist.'
            );
        }

        Schema::table('network_commands', function (Blueprint $table) {
            $table->dropIndex(
                'network_commands_session_type_created_index'
            );

            $table->unique(
                ['wifi_session_id', 'command_type'],
                'network_commands_session_type_unique'
            );
        });
    }
};
