<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            if (!Schema::hasColumn('employees', 'contract_start_date')) {
                $table->date('contract_start_date')->nullable()->after('hire_date');
            }
            if (!Schema::hasColumn('employees', 'contract_end_date')) {
                $table->date('contract_end_date')->nullable()->after('contract_start_date');
            }
            if (!Schema::hasColumn('employees', 'contract_duration_months')) {
                $table->unsignedInteger('contract_duration_months')->nullable()->after('contract_end_date');
            }
            if (!Schema::hasColumn('employees', 'contract_attachment')) {
                $table->string('contract_attachment')->nullable()->after('contract_duration_months');
            }
        });

        // Indexes for performance (idempotent-ish via try/catch at runtime not possible here; use names)
        Schema::table('employees', function (Blueprint $table) {
            $table->index('status', 'employees_status_idx');
            $table->index('department_id', 'employees_department_id_idx');
            $table->index('hire_date', 'employees_hire_date_idx');
            $table->index('device_user_id', 'employees_device_user_id_idx');
        });
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->index(['employee_id', 'date'], 'att_records_emp_date_idx');
            $table->index('date', 'att_records_date_idx');
        });
        Schema::table('attendance_device_logs', function (Blueprint $table) {
            $table->index(['device_user_id', 'timestamp'], 'att_logs_user_ts_idx');
        });
        Schema::table('advances_requests', function (Blueprint $table) {
            $table->index(['employee_id', 'status'], 'adv_req_emp_status_idx');
        });
        Schema::table('leaves', function (Blueprint $table) {
            $table->index(['employee_id', 'status', 'from_date', 'to_date'], 'leaves_emp_status_dates_idx');
        });
    }

    public function down(): void
    {
        Schema::table('leaves', function (Blueprint $table) {
            $table->dropIndex('leaves_emp_status_dates_idx');
        });
        Schema::table('advances_requests', function (Blueprint $table) {
            $table->dropIndex('adv_req_emp_status_idx');
        });
        Schema::table('attendance_device_logs', function (Blueprint $table) {
            $table->dropIndex('att_logs_user_ts_idx');
        });
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropIndex('att_records_emp_date_idx');
            $table->dropIndex('att_records_date_idx');
        });
        Schema::table('employees', function (Blueprint $table) {
            $table->dropIndex('employees_status_idx');
            $table->dropIndex('employees_department_id_idx');
            $table->dropIndex('employees_hire_date_idx');
            $table->dropIndex('employees_device_user_id_idx');
            $table->dropColumn(['contract_start_date','contract_end_date','contract_duration_months','contract_attachment']);
        });
    }
};
