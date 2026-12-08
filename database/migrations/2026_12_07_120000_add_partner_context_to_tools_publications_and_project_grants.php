<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('tools', function (Blueprint $table) {
            $table->string('partner_context')->default('HDRUK')->after('status');
        });

        Schema::table('publications', function (Blueprint $table) {
            $table->string('partner_context')->default('HDRUK')->after('status');
        });

        Schema::table('project_grants', function (Blueprint $table) {
            $table->string('partner_context')->default('HDRUK')->after('team_id');
        });

        DB::table('tools')->update(['partner_context' => 'HDRUK']);
        DB::table('publications')->update(['partner_context' => 'HDRUK']);
        DB::table('project_grants')->update(['partner_context' => 'HDRUK']);
    }

    public function down(): void
    {
        Schema::table('tools', function (Blueprint $table) {
            $table->dropColumn('partner_context');
        });

        Schema::table('publications', function (Blueprint $table) {
            $table->dropColumn('partner_context');
        });

        Schema::table('project_grants', function (Blueprint $table) {
            $table->dropColumn('partner_context');
        });
    }
};
