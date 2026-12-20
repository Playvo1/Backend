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
            DB::statement("ALTER TABLE bookings ALTER COLUMN status SET DEFAULT 'pending_payment'");
            DB::statement("ALTER TABLE bookings ADD CONSTRAINT bookings_status_check CHECK (status IN ('pending_payment', 'confirmed', 'cancelled'))");

            return;
        }

        Schema::table('bookings', function (Blueprint $table) {
            $table->enum('status', [
                'pending_payment',
                'confirmed',
                'cancelled',
            ])->default('pending_payment')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE bookings DROP CONSTRAINT IF EXISTS bookings_status_check');
        }

        Schema::table('bookings', function (Blueprint $table) {
            $table->string('status')
                ->default('pending')
                ->change();
        });
    }
};
