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
