<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // PostgreSQL can't turn a column into an enum through change(),
        // so the same allowed values are enforced with a check constraint.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE payment_receipts ALTER COLUMN status SET DEFAULT 'pending'");
            DB::statement("ALTER TABLE payment_receipts ADD CONSTRAINT payment_receipts_status_check CHECK (status IN ('pending', 'verified', 'rejected'))");

            return;
        }

        Schema::table('payment_receipts', function (Blueprint $table) {
            $table->enum('status', [
                'pending',
                'verified',
                'rejected',
            ])->default('pending')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE payment_receipts DROP CONSTRAINT IF EXISTS payment_receipts_status_check');
        }

        Schema::table('payment_receipts', function (Blueprint $table) {
            $table->string('status')
                ->default('pending')
                ->change();
        });
    }
};
