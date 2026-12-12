<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A UPC code can exist once. Nothing enforced it before, so duplicate rows are removed first:
     * of each group the row kept is a used one if there is one, then the earliest. If any row of
     * the group was used the kept row is marked used, so a code on a listing is never handed out again.
     * Nothing references upc_codes.id (listings store the code itself), so removing rows loses no links.
     */
    public function up(): void
    {
        DB::table('upc_codes')
            ->select('upc_code')
            ->groupBy('upc_code')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('upc_code')
            ->pluck('upc_code')
            ->chunk(500)
            ->each(function ($codes) {
                $rows = DB::table('upc_codes')
                    ->whereIn('upc_code', $codes->all())
                    ->orderByDesc('is_used')
                    ->orderByRaw('created_at IS NULL')
                    ->orderBy('created_at')
                    ->orderBy('sequence_id')
                    ->orderBy('id')
                    ->get();

                foreach ($rows->groupBy('upc_code') as $group) {
                    $keep = $group->first();
                    $duplicates = $group->slice(1);

                    Log::info('Removing duplicate upc_codes rows before adding the unique index', [
                        'kept' => $keep,
                        'removed' => $duplicates->values()->all(),
                    ]);

                    // rows are ordered used first, so the kept row is already used when any row was
                    DB::table('upc_codes')->whereIn('id', $duplicates->pluck('id')->all())->delete();
                }
            });

        if (!Schema::hasIndex('upc_codes', ['upc_code'], 'unique')) {
            Schema::table('upc_codes', function (Blueprint $table) {
                $table->unique('upc_code', 'upc_codes_upc_code_unique');
            });
        }
    }

    /**
     * Reverse the migrations. The removed duplicates are not restored (they are in the log).
     */
    public function down(): void
    {
        if (Schema::hasIndex('upc_codes', 'upc_codes_upc_code_unique')) {
            Schema::table('upc_codes', function (Blueprint $table) {
                $table->dropUnique('upc_codes_upc_code_unique');
            });
        }
    }
};
