
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wifi_session_credentials', function (Blueprint $table) {
            $table->dropUnique('wifi_session_credentials_username_unique');

            $table->text('password')->nullable()->change();

            $table->index(
                ['network_integration_id', 'username'],
                'wifi_credentials_integration_username_index'
            );
        });
    }

    public function down(): void
    {
        // Historical MAC credentials may now share the same username.
        // Restore the old unique constraint only after resolving duplicates.
        $duplicatesExist = \Illuminate\Support\Facades\DB::table(
            'wifi_session_credentials'
        )
            ->select('username')
            ->groupBy('username')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        $nullPasswordsExist = \Illuminate\Support\Facades\DB::table(
            'wifi_session_credentials'
        )
            ->whereNull('password')
            ->exists();

        if ($duplicatesExist || $nullPasswordsExist) {
            throw new RuntimeException(
                'Cannot reverse MAC authentication migration while duplicate usernames or null passwords exist.'
            );
        }

        Schema::table('wifi_session_credentials', function (Blueprint $table) {
            $table->dropIndex(
                'wifi_credentials_integration_username_index'
            );

            $table->text('password')->nullable(false)->change();

            $table->unique('username');
        });
    }
};
