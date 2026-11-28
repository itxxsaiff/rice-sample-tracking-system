<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One dispatch = one buyer + one or more samples (additive only).
 *
 * Each row of sample_dispatches stays one sample sent to one buyer, with its
 * own answer and trucks. Rows sent together now share:
 *  - group_uuid:   the dispatch they belong to (also known offline),
 *  - group_number: its number, e.g. DSP-0037 (rows: DSP-0037/1, DSP-0037/2 …).
 * Existing rows become one-sample dispatches under their own number; nothing
 * is dropped or rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sample_dispatches', function (Blueprint $table) {
            if (! Schema::hasColumn('sample_dispatches', 'group_uuid')) {
                $table->uuid('group_uuid')->nullable()->after('uuid');
            }
            if (! Schema::hasColumn('sample_dispatches', 'group_number')) {
                $table->string('group_number', 30)->nullable()->after('dispatch_number');
            }
        });

        DB::table('sample_dispatches')->whereNull('group_uuid')->update(['group_uuid' => DB::raw('uuid')]);
        DB::table('sample_dispatches')->whereNull('group_number')->update(['group_number' => DB::raw('dispatch_number')]);

        Schema::table('sample_dispatches', function (Blueprint $table) {
            $table->index('group_uuid');
            $table->index('group_number');
        });
    }

    public function down(): void
    {
        Schema::table('sample_dispatches', function (Blueprint $table) {
            $table->dropIndex(['group_uuid']);
            $table->dropIndex(['group_number']);
            $table->dropColumn(['group_uuid', 'group_number']);
        });
    }
};
