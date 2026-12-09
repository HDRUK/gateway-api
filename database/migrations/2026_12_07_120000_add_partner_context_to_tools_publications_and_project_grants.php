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

        // Tools and publications have never stored a partner. Dataset extraction
        // only links an existing row to a dataset version, and one row can be
        // linked to datasets from more than one partner, so existing rows are HDRUK.
        DB::table('tools')->update(['partner_context' => 'HDRUK']);
        DB::table('publications')->update(['partner_context' => 'HDRUK']);

        // Project grants extracted from dataset metadata use that dataset's pid.
        // Inherit the dataset partner; grants with no single matching dataset stay HDRUK.
        DB::table('project_grants')->update(['partner_context' => 'HDRUK']);

        $grantPartners = DB::table('project_grants')
            ->join('datasets', 'datasets.pid', '=', 'project_grants.pid')
            ->whereNotNull('datasets.partner_context')
            ->select('project_grants.id as grant_id', 'datasets.partner_context')
            ->get()
            ->groupBy('grant_id');

        foreach ($grantPartners as $grantId => $rows) {
            $partners = $rows->pluck('partner_context')->unique()->values();
            if ($partners->count() !== 1) {
                continue;
            }

            DB::table('project_grants')
                ->where('id', $grantId)
                ->update(['partner_context' => $partners->first()]);
        }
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
