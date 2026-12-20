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
            DB::statement("ALTER TABLE venues ALTER COLUMN status SET DEFAULT 'active'");
            DB::statement("ALTER TABLE venues ADD CONSTRAINT venues_status_check CHECK (status IN ('active', 'inactive'))");

            return;
        }

        Schema::table('venues', function (Blueprint $table) {
            $table->enum('status', [
                'active',
                'inactive',
            ])->default('active')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE venues DROP CONSTRAINT IF EXISTS venues_status_check');
        }

        Schema::table('venues', function (Blueprint $table) {
            $table->string('status')
                ->default('pending')
                ->change();
        });
    }
};
