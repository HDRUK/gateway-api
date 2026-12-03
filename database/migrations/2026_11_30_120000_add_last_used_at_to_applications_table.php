<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            // Latest authenticated API call by this integration (see
            // JwtMiddleware). Null means it has never been used.
            $table->timestamp('last_used_at')->nullable()->after('enabled');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn('last_used_at');
        });
    }
};
