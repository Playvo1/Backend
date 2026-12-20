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
            DB::statement("ALTER TABLE time_slots ALTER COLUMN status SET DEFAULT 'available'");
            DB::statement("ALTER TABLE time_slots ADD CONSTRAINT time_slots_status_check CHECK (status IN ('available', 'booked', 'blocked'))");

            return;
        }

        Schema::table('time_slots', function (Blueprint $table) {
            $table->enum('status', [
                'available',
                'booked',
                'blocked',
            ])->default('available')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE time_slots DROP CONSTRAINT IF EXISTS time_slots_status_check');
        }

        Schema::table('time_slots', function (Blueprint $table) {
            $table->string('status')
                ->default('available')
                ->change();
        });
    }
};
