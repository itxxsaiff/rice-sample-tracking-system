<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Active / inactive samples and the quantity the mill is offering (additive only).
 *  - lot_quantity + lot_unit (+ lot_bag_kg for bags): e.g. 2000 bags of 40 kg,
 *  - is_active: inactive samples stay in the register but cannot be dispatched.
 *    They switch off by themselves once the whole quantity is loaded
 *    (deactivated_reason = sold_out) or by hand (manual).
 * Existing samples start active with no quantity.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('samples', function (Blueprint $table) {
            if (! Schema::hasColumn('samples', 'is_active')) {
                $table->boolean('is_active')->default(true)->after('notes');
                $table->decimal('lot_quantity', 12, 2)->nullable()->after('quantity_unit');
                $table->string('lot_unit', 20)->nullable()->after('lot_quantity');
                $table->decimal('lot_bag_kg', 8, 2)->nullable()->after('lot_unit');
                $table->timestamp('deactivated_at')->nullable()->after('is_active');
                $table->string('deactivated_reason', 20)->nullable()->after('deactivated_at');
                $table->index('is_active');
            }
        });
    }

    public function down(): void
    {
        Schema::table('samples', function (Blueprint $table) {
            $table->dropIndex(['is_active']);
            $table->dropColumn(['is_active', 'lot_quantity', 'lot_unit', 'lot_bag_kg', 'deactivated_at', 'deactivated_reason']);
        });
    }
};
