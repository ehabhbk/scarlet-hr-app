<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CleanupDuplicateAttendance extends Command
{
    protected $signature = 'attendance:cleanup-duplicates {--force : حذف الصفوف المكررة فعلياً، وبدونه عرض فقط}';

    protected $description = 'تنظيف سجلات الحضور والبصمات المكررة الناتجة عن مزامنة سابقة';

    public function handle(): int
    {
        $force = (bool) $this->option('force');

        // سجلات الحضور المطابقة تماماً: نفس الموظف/اليوم/الدخول/الانصراف/حالة الغياب
        $recordGroups = DB::table('attendance_records')
            ->select(
                'employee_id',
                'date',
                'check_in_time',
                'check_out_time',
                'is_absent',
                DB::raw('COUNT(*) as duplicates_count'),
                DB::raw('MIN(id) as keep_id')
            )
            ->groupBy('employee_id', 'date', 'check_in_time', 'check_out_time', 'is_absent')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        $recordDuplicates = 0;
        foreach ($recordGroups as $group) {
            $recordDuplicates += (int) $group->duplicates_count - 1;
            if (!$force) {
                continue;
            }

            DB::table('attendance_records')
                ->where('id', '!=', $group->keep_id)
                ->where(function ($q) use ($group) {
                    $q->where('employee_id', $group->employee_id)
                        ->where('date', $group->date);
                    $this->matchNullable($q, 'check_in_time', $group->check_in_time);
                    $this->matchNullable($q, 'check_out_time', $group->check_out_time);
                    $this->matchNullable($q, 'is_absent', $group->is_absent);
                })
                ->delete();
        }

        // بصمات الجهاز المكررة (تحدث غالباً عندما تكون state = NULL)
        $logGroups = DB::table('attendance_device_logs')
            ->select(
                'device_user_id',
                'timestamp',
                'state',
                DB::raw('COUNT(*) as duplicates_count'),
                DB::raw('MIN(id) as keep_id')
            )
            ->groupBy('device_user_id', 'timestamp', 'state')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        $logDuplicates = 0;
        foreach ($logGroups as $group) {
            $logDuplicates += (int) $group->duplicates_count - 1;
            if (!$force) {
                continue;
            }

            DB::table('attendance_device_logs')
                ->where('id', '!=', $group->keep_id)
                ->where(function ($q) use ($group) {
                    $q->where('device_user_id', $group->device_user_id)
                        ->where('timestamp', $group->timestamp);
                    $this->matchNullable($q, 'state', $group->state);
                })
                ->delete();
        }

        $verb = $force ? 'تم حذف' : 'سيتم حذف';
        $this->info("{$verb} " . $recordDuplicates . ' سجل حضور مكرر و ' . $logDuplicates . ' بصمة مكررة.');

        if (!$force) {
            $this->comment('لتنفيذ الحذف الفعلي: php artisan attendance:cleanup-duplicates --force');
        }

        return self::SUCCESS;
    }

    private function matchNullable($query, string $column, $value): void
    {
        if ($value === null) {
            $query->whereNull($column);
        } else {
            $query->where($column, $value);
        }
    }
}
