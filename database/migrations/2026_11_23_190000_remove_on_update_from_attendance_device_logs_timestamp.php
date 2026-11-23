<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ON UPDATE CURRENT_TIMESTAMP على عمود timestamp كان يغيّر وقت البصمة
     * عند تحديث processed_at، فيصطدم بالـ unique key أثناء المزامنة.
     */
    public function up(): void
    {
        if (!Schema::hasTable('attendance_device_logs') || !Schema::hasColumn('attendance_device_logs', 'timestamp')) {
            return;
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement('
                ALTER TABLE attendance_device_logs
                MODIFY COLUMN timestamp TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ');
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('attendance_device_logs') || !Schema::hasColumn('attendance_device_logs', 'timestamp')) {
            return;
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement('
                ALTER TABLE attendance_device_logs
                MODIFY COLUMN timestamp TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ');
        }
    }
};
