<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRecord;
use App\Models\AttendanceDeviceLog;
use App\Models\Employee;
use App\Models\WorkShift;
use App\Models\Setting;
use App\Models\Warning;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;

class AttendanceRecordController extends Controller
{
    public function index(Request $request)
    {
        $query = AttendanceRecord::with([
            'employee' => function($q) {
                // تشمل المحذوفين حتى تظهر أسماؤهم بدلاً من "-"
                $q->withTrashed()->with(['attendanceDevice', 'workShift', 'rotationGroup']);
            },
            'warning'
        ]);
        
        if ($request->employee_id) {
            $query->where('employee_id', $request->employee_id);
        }
        
        // Support month parameter (YYYY-MM format) for calendar page
        if ($request->month && !$request->from_date && !$request->to_date) {
            $monthStart = Carbon::parse($request->month . '-01')->startOfMonth();
            $monthEnd = $monthStart->copy()->endOfMonth();
            $query->where('date', '>=', $monthStart->toDateString());
            $query->where('date', '<=', $monthEnd->toDateString());
        }
        
        // نطاق التاريخ: سجلات اليوم نفسه + السجلات التي انصرافها داخل النطاق،
        // حتى لا تختفي بصمة اليوم التي سُجِّلت انصرافاً لجلسة يوم سابق
        // (مثل انصراف 12:04 اليوم لجلسة 10-04).
        if ($request->from_date || $request->to_date) {
            $from = $request->from_date ?? $request->to_date;
            $to = $request->to_date ?? $request->from_date;
            $query->where(function ($q) use ($from, $to) {
                $q->whereBetween('date', [$from, $to]);
                $q->orWhere(function ($q2) use ($from, $to) {
                    $q2->whereNotNull('check_out_time')
                        ->where('check_out_time', '>=', $from . ' 00:00:00')
                        ->where('check_out_time', '<=', $to . ' 23:59:59');
                });
            });
        }
        
        $perPage = $request->input('per_page', 50);
        $records = $query->orderBy('date', 'desc')->paginate($perPage);
        
        // Add device info from attendance_device_logs
        // + ثواني التأخير/التبكير الدقيقة للعرض (ساعات ودقائق وثوانٍ) بدل الدقائق فقط
        $tz = 'Africa/Khartoum';
        $shiftCache = [];
        $records->getCollection()->transform(function($record) use ($tz, &$shiftCache) {
            if ($record->employee && $record->employee->device_user_id) {
                $log = \App\Models\AttendanceDeviceLog::where('device_user_id', $record->employee->device_user_id)
                    ->whereDate('timestamp', $record->date)
                    ->first();

                if ($log && $log->device_id) {
                    $device = \App\Models\AttendanceDevice::find($log->device_id);
                    if ($device) {
                        $record->device_name = $device->name;
                        $record->device_host = $device->host;
                    }
                }
            }

            try {
                $employee = $record->employee;
                $recordDate = $record->date instanceof Carbon ? $record->date->format('Y-m-d') : $record->date;
                $effShiftId = $employee ? $employee->getEffectiveShiftForDate($recordDate) : null;
                if (!$effShiftId && $employee) {
                    $effShiftId = $employee->work_shift_id;
                }
                $shift = null;
                if ($effShiftId) {
                    if (!array_key_exists($effShiftId, $shiftCache)) {
                        $shiftCache[$effShiftId] = WorkShift::find($effShiftId);
                    }
                    $shift = $shiftCache[$effShiftId];
                }
                $shiftFromFallback = false;
                if (!$shift && $record->check_in_time) {
                    $probe = $record->check_in_time instanceof Carbon
                        ? $record->check_in_time->setTimezone($tz)
                        : Carbon::parse($record->check_in_time)->setTimezone($tz);
                    $matched = WorkShift::matchForPunch($probe, $tz);
                    if ($matched) {
                        $shift = $matched;
                        $shiftFromFallback = true;
                    }
                }

                if ($shift) {
                    $shiftStart = $shift->start_time;
                    $shiftEnd = $shift->end_time;
                    $overnight = $shift->is_overnight || $shiftEnd < $shiftStart;

                    if ($record->check_in_time && $record->check_in_delay_minutes > 0) {
                        $startDT = Carbon::parse($recordDate . ' ' . $shiftStart, $tz);
                        $actual = $record->check_in_time instanceof Carbon
                            ? $record->check_in_time->setTimezone($tz)
                            : Carbon::parse($record->check_in_time)->setTimezone($tz);
                        if ($overnight && $actual->format('H:i:s') <= $shiftEnd) {
                            $startDT->subDay();
                        }
                        $record->check_in_delay_seconds = $actual->gte($startDT)
                            ? $startDT->diffInSeconds($actual)
                            : 0;
                    }

                    if ($record->check_out_time && $record->check_out_early_minutes > 0) {
                        // ثواني التبكير مقابل أقرب لحظة نهاية فعلية (نفس قاعدة الحضور)
                        $endDT = Carbon::parse($recordDate . ' ' . $shiftEnd, $tz);
                        if ($shiftFromFallback) {
                            $probeOut = $record->check_out_time instanceof Carbon
                                ? $record->check_out_time->setTimezone($tz)
                                : Carbon::parse($record->check_out_time)->setTimezone($tz);
                            $matchedEnd = WorkShift::matchEndDateTime($probeOut, $tz);
                            if ($matchedEnd) {
                                $endDT = $matchedEnd;
                            } elseif ($overnight) {
                                $endDT->addDay();
                            }
                        } elseif ($overnight) {
                            $endDT->addDay();
                        }
                        $actualOut = $record->check_out_time instanceof Carbon
                            ? $record->check_out_time->setTimezone($tz)
                            : Carbon::parse($record->check_out_time)->setTimezone($tz);
                        $record->check_out_early_seconds = $actualOut->lt($endDT)
                            ? $actualOut->diffInSeconds($endDT)
                            : 0;
                    }
                }
            } catch (\Exception $e) {
                // عند أي خلل يُترَك العرض بالدقائق كما كان
            }

            return $record;
        });
        
        return response()->json($records);
    }

    public function store(Request $request)
    {
        // التسجيل اليدوي صلاحية مستقلة (نفس فكرة زر «قبول عذر»)
        if (!$this->userHasAnyPermission($request, ['attendance.manual_entry', 'attendance.manage'])) {
            return response()->json(['error' => 'ليس لديك صلاحية التسجيل اليدوي للحضور'], 403);
        }

        $data = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'date' => 'required|date',
            'check_in_time' => 'nullable',
            'check_out_time' => 'nullable',
            'check_in_type' => 'nullable|string|in:early,on_time,late',
            'check_out_type' => 'nullable|string|in:early,on_time,late',
            'notes' => 'nullable|string',
        ]);
        
        // Use Africa/Khartoum timezone
        $tz = 'Africa/Khartoum';
        
        // Parse times properly - accept time string or datetime
        $checkInTime = null;
        $checkOutTime = null;
        
        if (!empty($data['check_in_time'])) {
            if (strpos($data['check_in_time'], '-') !== false || strpos($data['check_in_time'], 'T') !== false) {
                $checkInTime = Carbon::parse($data['check_in_time'])->setTimezone($tz);
            } else {
                $checkInTime = Carbon::parse($data['date'] . ' ' . $data['check_in_time'], $tz);
            }
        }
        
        if (!empty($data['check_out_time'])) {
            if (strpos($data['check_out_time'], '-') !== false || strpos($data['check_out_time'], 'T') !== false) {
                $checkOutTime = Carbon::parse($data['check_out_time'])->setTimezone($tz);
            } else {
                $checkOutTime = Carbon::parse($data['date'] . ' ' . $data['check_out_time'], $tz);
            }
        }
        
        $record = AttendanceRecord::updateOrCreate(
            [
                'employee_id' => $data['employee_id'],
                'date' => $data['date'],
            ],
            [
                'check_in_time' => $checkInTime,
                'check_out_time' => $checkOutTime,
                'notes' => $data['notes'] ?? null,
            ]
        );
        
        // Auto-calculate types and deductions
        if ($checkInTime || $checkOutTime) {
            $this->calculateDeductions($record);
        }
        
        // Apply manual type overrides after calculation
        $typeUpdates = [];
        if (!empty($data['check_in_type'])) {
            $typeUpdates['check_in_type'] = $data['check_in_type'];
        }
        if (!empty($data['check_out_type'])) {
            $typeUpdates['check_out_type'] = $data['check_out_type'];
        }
        if ($typeUpdates) {
            $record->update($typeUpdates);
        }
        
        // Refresh to get calculated values
        $record->refresh();
        
        return response()->json($record->load('employee'));
    }

    public function update(Request $request, $id)
    {
        $record = AttendanceRecord::findOrFail($id);

        $data = $request->validate([
            'punch_kind' => 'nullable|string|in:in,out',
            'edit_type' => 'nullable|string',
            'fingerprint_time' => 'nullable',
            'check_in_time' => 'nullable',
            'check_out_time' => 'nullable',
            'check_in_type' => 'nullable|string|in:early,on_time,late',
            'check_out_type' => 'nullable|string|in:early,on_time,late',
            'notes' => 'nullable|string',
        ]);

        // تعديل بصمة مفردة من نافذة «تعديل البصمة»: صلاحية مستقلة مثل زر قبول العذر.
        if (!empty($data['punch_kind'])) {
            if (!$this->userHasAnyPermission($request, ['attendance.edit_punch', 'attendance.manage'])) {
                return response()->json(['error' => 'ليس لديك صلاحية تعديل البصمة'], 403);
            }
            return $this->updateSinglePunch($record, $data);
        }

        $tz = 'Africa/Khartoum';
        $updates = [];

        $dateStr = is_string($record->date) ? substr($record->date, 0, 10) : $record->date->format('Y-m-d');

        if (array_key_exists('check_in_time', $data)) {
            if (empty($data['check_in_time'])) {
                $updates['check_in_time'] = null;
                $updates['check_in_type'] = null;
                $updates['has_delay'] = false;
                $updates['check_in_delay_minutes'] = 0;
                $updates['delay_deduction'] = 0;
                $updates['delay_excused'] = false;
            } else {
                if (strpos($data['check_in_time'], 'T') !== false) {
                    $updates['check_in_time'] = Carbon::parse($data['check_in_time'])->setTimezone($tz);
                } else {
                    $updates['check_in_time'] = Carbon::parse($dateStr . ' ' . $data['check_in_time'], $tz);
                }
            }
        }

        if (array_key_exists('check_out_time', $data)) {
            if (empty($data['check_out_time'])) {
                $updates['check_out_time'] = null;
                $updates['check_out_type'] = null;
                $updates['check_out_early_minutes'] = 0;
                $updates['early_leave_deduction'] = 0;
                $updates['check_out_excused'] = false;
            } else {
                if (strpos($data['check_out_time'], 'T') !== false) {
                    $updates['check_out_time'] = Carbon::parse($data['check_out_time'])->setTimezone($tz);
                } else {
                    $updates['check_out_time'] = Carbon::parse($dateStr . ' ' . $data['check_out_time'], $tz);
                }
            }
        }

        $manualCheckInType = null;
        $manualCheckOutType = null;

        if (!empty($data['check_in_type'])) {
            $manualCheckInType = $data['check_in_type'];
            $updates['check_in_type'] = $data['check_in_type'];
            if ($data['check_in_type'] === 'late' && $record->check_in_delay_minutes > 0) {
                $updates['has_delay'] = true;
            } elseif ($data['check_in_type'] === 'on_time' || $data['check_in_type'] === 'early') {
                $updates['has_delay'] = false;
                $updates['delay_deduction'] = 0;
            }
        }

        if (!empty($data['check_out_type'])) {
            $manualCheckOutType = $data['check_out_type'];
            $updates['check_out_type'] = $data['check_out_type'];
        }

        if (isset($data['notes'])) {
            $updates['notes'] = $data['notes'];
        }

        $record->update($updates);

        $this->calculateDeductions($record, $manualCheckInType, $manualCheckOutType);

        $record->refresh();

        return response()->json($record->load('employee'));
    }

    /**
     * فحص صلاحية الحضور بنفس طريقة «قبول عذر»: الأدمن (*) أو إحدى الصلاحيات المذكورة.
     */
    private function userHasAnyPermission(Request $request, array $permissions): bool
    {
        $user = $request->user();
        if (!$user) {
            return false;
        }

        $perms = $user->role?->permissions ?? [];
        if (is_string($perms)) {
            $perms = [$perms];
        }
        if (!is_array($perms)) {
            return false;
        }
        if (in_array('*', $perms, true)) {
            return true;
        }

        foreach ($permissions as $permission) {
            if (in_array($permission, $perms, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * تعديل البصمة في مكانها داخل نفس السجل (نفس المعرّف) فلا تختفي من السجل.
     * تحويل حضور ↔ انصراف ينقل البصمة إلى الحقل الآخر في نفس الصف، وأي بصمة
     * كانت تشغل الحقل الآخر تُحفظ في صف مستقل حتى لا تضيع.
     * يُسجَّل اتجاه البصمة المعدّلة ليكون اتجاه البصمة التالية معاكساً له.
     */
    private function updateSinglePunch(AttendanceRecord $record, array $data)
    {
        if (empty($data['fingerprint_time'])) {
            return response()->json(['error' => 'وقت البصمة مطلوب'], 422);
        }

        $tz = 'Africa/Khartoum';

        // النوع المختار في نافذة التعديل يحدد الحقل الهدف (نتعامل مع checkout و check_out).
        $editType = strtolower(str_replace('_', '', (string) ($data['edit_type'] ?? '')));
        $isIn = !str_contains($editType, 'checkout');
        $targetField = $isIn ? 'check_in_time' : 'check_out_time';
        $targetTypeField = $isIn ? 'check_in_type' : 'check_out_type';
        $targetExtraFields = $isIn
            ? ['check_in_delay_minutes' => 0, 'has_delay' => false, 'delay_deduction' => 0, 'delay_excused' => false, 'check_in_excused' => false]
            : ['check_out_early_minutes' => 0, 'early_leave_deduction' => 0, 'check_out_excused' => false];

        // اتجاه البصمة الأصلية كما أرسلته الواجهة، مع تحقق من الحقل الممتلئ فعلاً.
        $originalKind = strtolower((string) ($data['punch_kind'] ?? ''));
        if (!in_array($originalKind, ['in', 'out'], true)) {
            $originalKind = !empty($record->check_out_time) && empty($record->check_in_time) ? 'out' : 'in';
        }
        $sourceField = $originalKind === 'out' ? 'check_out_time' : 'check_in_time';
        $sourceTypeField = $originalKind === 'out' ? 'check_out_type' : 'check_in_type';
        // إن كانت الواجهة ترسل اتجاهاً قديماً/خاطئاً نعتمد الحقل الممتلئ حتى لا نحذف بصمة أخرى.
        if (empty($record->{$sourceField})) {
            $sourceField = $targetField === 'check_in_time' ? 'check_out_time' : 'check_in_time';
            $sourceTypeField = $sourceField === 'check_in_time' ? 'check_in_type' : 'check_out_type';
        }
        $typeChanged = $sourceField !== $targetField;

        $rawTime = $data['fingerprint_time'];
        $recordDate = $record->date instanceof Carbon ? $record->date->toDateString() : substr((string) $record->date, 0, 10);
        if (strpos($rawTime, 'T') !== false) {
            $punchTime = Carbon::parse($rawTime)->setTimezone($tz);
        } else {
            $punchTime = Carbon::parse($recordDate . ' ' . $rawTime, $tz);
        }

        if (str_contains($editType, 'early')) {
            $type = 'early';
        } elseif (str_contains($editType, 'late')) {
            $type = 'late';
        } else {
            $type = 'on_time';
        }

        // عند تغيير النوع: نحتفظ بالبصمة الأخرى في صف مستقل، ثم نفرغ حقلها
        // في نفس السجل قبل كتابة البصمة المعدّلة مكانها.
        if ($typeChanged) {
            if (!empty($record->{$targetField})) {
                $otherPunch = $record->{$targetField} instanceof Carbon
                    ? $record->{$targetField}->copy()->setTimezone($tz)
                    : Carbon::parse($record->{$targetField})->setTimezone($tz);

                AttendanceRecord::create([
                    'employee_id' => $record->employee_id,
                    'date' => $otherPunch->toDateString(),
                    $targetField => $otherPunch,
                    $targetTypeField => $record->{$targetTypeField} ?: 'on_time',
                    'notes' => 'بصمة أصلية احتُفظ بها عند تعديل نوع بصمة أخرى',
                ]);
            }

            $record->{$sourceField} = null;
            $record->{$sourceTypeField} = null;
            // تنظيف قيم الخصم/Tأخير الخاصة بالبصمة القديمة حتى لا تظهر على البصمة الجديدة.
            if ($sourceField === 'check_in_time') {
                $record->check_in_delay_minutes = 0;
                $record->has_delay = false;
                $record->delay_deduction = 0;
                $record->delay_excused = false;
                $record->check_in_excused = false;
            } else {
                $record->check_out_early_minutes = 0;
                $record->early_leave_deduction = 0;
                $record->check_out_excused = false;
            }
        }

        // البصمة المعدّلة تُكتب في نفس السجل (نفس المعرّف).
        $record->{$targetField} = $punchTime;
        $record->{$targetTypeField} = $type;
        foreach ($targetExtraFields as $field => $value) {
            $record->{$field} = $value;
        }
        if (array_key_exists('notes', $data)) {
            $record->notes = $data['notes'];
        }

        // إن صار السجل بصمة واحدة نضع تاريخها الصحيح ليظهر في النطاق المطلوب.
        $otherField = $isIn ? 'check_out_time' : 'check_in_time';
        if (empty($record->{$otherField})) {
            $record->date = $punchTime->toDateString();
        }
        $record->is_absent = false;

        $this->calculateDeductions($record, $isIn ? $type : null, $isIn ? null : $type);
        $record->refresh();

        // البصمة التالية للجهاز تعاكس هذه البصمة المعدّلة.
        $this->setManualPunchState($record->employee_id, $isIn ? 'in' : 'out', $punchTime, $record->id);

        return response()->json([
            'message' => 'تم تعديل البصمة بنجاح',
            'record' => $record->load('employee'),
        ]);
    }

    /** اتجاه آخر بصمة عُدّلت يدوياً (مرجع البصمة التالية). */
    private function getManualPunchState($employeeId): ?array
    {
        $setting = Setting::where('key', 'attendance_manual_punch_state')->first();
        $value = $setting && is_array($setting->value) ? $setting->value : [];

        return $value[(string) $employeeId] ?? null;
    }

    private function setManualPunchState($employeeId, string $type, Carbon $at, int $recordId): void
    {
        $setting = Setting::firstOrNew(['key' => 'attendance_manual_punch_state']);
        $value = $setting->value && is_array($setting->value) ? $setting->value : [];
        $value[(string) $employeeId] = [
            'type' => $type,
            'at' => $at->toDateTimeString(),
            'record_id' => $recordId,
        ];
        $setting->value = $value;
        $setting->save();
    }

    private function clearManualPunchState($employeeId): void
    {
        $this->clearManualPunchStates([$employeeId]);
    }

    /** قراءة كل الحالات في استعلام واحد بدل استعلام لكل موظف أثناء المزامنة. */
    private function getAllManualPunchStates(): array
    {
        $setting = Setting::where('key', 'attendance_manual_punch_state')->first();
        $value = $setting && is_array($setting->value) ? $setting->value : [];

        $states = [];
        foreach ($value as $employeeId => $state) {
            $states[(string) $employeeId] = $state;
        }
        return $states;
    }

    private function clearManualPunchStates(array $employeeIds): void
    {
        if (empty($employeeIds)) {
            return;
        }
        $setting = Setting::where('key', 'attendance_manual_punch_state')->first();
        if (!$setting || !is_array($setting->value)) {
            return;
        }
        $value = $setting->value;
        foreach ($employeeIds as $employeeId) {
            unset($value[(string) $employeeId]);
        }
        $setting->value = $value;
        $setting->save();
    }

    public function excuseDelay(Request $request, $id)
    {
        if (!$this->userHasAnyPermission($request, ['attendance.excuse', 'attendance.manage'])) {
            return response()->json(['error' => 'ليس لديك صلاحية قبول العذر'], 403);
        }
        
        $record = AttendanceRecord::findOrFail($id);
        
        $record->update([
            'delay_excused' => true,
            'check_in_excused' => true,
            'check_in_excuse_reason' => $request->reason ?? 'عذر مقبول',
            'has_delay' => false,
            'delay_deduction' => 0,
            'total_deduction' => $record->early_leave_deduction + $record->absence_deduction,
        ]);
        
        return response()->json($record->load('employee'));
    }

    public function excuseEarlyLeave(Request $request, $id)
    {
        if (!$this->userHasAnyPermission($request, ['attendance.excuse', 'attendance.manage'])) {
            return response()->json(['error' => 'ليس لديك صلاحية قبول العذر'], 403);
        }
        
        $record = AttendanceRecord::findOrFail($id);
        
        $record->update([
            'check_out_excused' => true,
            'check_out_excuse_reason' => $request->reason ?? 'عذر مقبول',
            'early_leave_deduction' => 0,
            'total_deduction' => $record->delay_deduction + $record->absence_deduction,
        ]);
        
        return response()->json($record->load('employee'));
    }

    public function excuseAbsence(Request $request, $id)
    {
        if (!$this->userHasAnyPermission($request, ['attendance.excuse', 'attendance.manage'])) {
            return response()->json(['error' => 'ليس لديك صلاحية قبول العذر'], 403);
        }
        
        $record = AttendanceRecord::findOrFail($id);
        
        $record->update([
            'absence_excused' => true,
            'absence_excuse_reason' => $request->reason ?? 'عذر مقبول',
            'absence_deduction' => 0,
            'total_deduction' => $record->delay_deduction + $record->early_leave_deduction,
        ]);
        
        return response()->json($record->load('employee'));
    }

    public function cancelDeduction($id)
    {
        $record = AttendanceRecord::findOrFail($id);
        
        $record->update([
            'deduction_applied' => false,
            'total_deduction' => 0,
        ]);
        
        return response()->json($record->load('employee'));
    }

    public function applyDeduction($id)
    {
        $record = AttendanceRecord::findOrFail($id);
        
        $record->update([
            'deduction_applied' => true,
        ]);
        
        return response()->json($record->load('employee'));
    }

    public function calculateDeductions(AttendanceRecord $record, ?string $manualCheckInType = null, ?string $manualCheckOutType = null)
    {
        $employee = $record->employee;
        $tz = 'Africa/Khartoum';
        
        // Get attendance settings
        $settings = Setting::where('key', 'attendance')->first();
        $attendanceSettings = $settings ? $settings->value : [];
        
        // Use defaults if settings not set or invalid
        $allowedDelayMinutes = isset($attendanceSettings['allowed_delay_minutes']) && $attendanceSettings['allowed_delay_minutes'] > 0 
            ? (int)$attendanceSettings['allowed_delay_minutes'] 
            : 5;
        $lateDeductionPercent = isset($attendanceSettings['late_deduction_percent']) && $attendanceSettings['late_deduction_percent'] > 0 
            ? (float)$attendanceSettings['late_deduction_percent'] 
            : 1.5;
        $delayBeforeWarning = isset($attendanceSettings['delay_before_warning']) && $attendanceSettings['delay_before_warning'] > 0 
            ? (int)$attendanceSettings['delay_before_warning'] 
            : 2;
        $delayBeforeDeduction = isset($attendanceSettings['delay_before_deduction']) && $attendanceSettings['delay_before_deduction'] > 0 
            ? (int)$attendanceSettings['delay_before_deduction'] 
            : 1;
        
        // Get employee's shift (supports rotation)
        $shift = null;
        $recordDate = $record->date instanceof Carbon ? $record->date->format('Y-m-d') : $record->date;
        $effectiveShiftId = $employee->getEffectiveShiftForDate($recordDate);
        if ($effectiveShiftId) {
            $shift = WorkShift::find($effectiveShiftId);
        } elseif ($employee->work_shift_id) {
            $shift = WorkShift::find($employee->work_shift_id);
        }
        
        // If no shift assigned, match the check-in punch to the nearest shift.
        $shiftFromFallback = false;
        if (!$shift && $record->check_in_time) {
            $actualCheckIn = $record->check_in_time instanceof Carbon
                ? $record->check_in_time->setTimezone($tz)
                : Carbon::parse($record->check_in_time)->setTimezone($tz);
            $matched = WorkShift::matchForPunch($actualCheckIn, $tz);
            if ($matched) {
                $shift = $matched;
                $shiftFromFallback = true;
            }
        }
        
        // If still no shift found, use default times
        $shiftStart = $shift ? $shift->start_time : '08:00';
        $shiftEnd = $shift ? $shift->end_time : '17:00';
        $expectedHours = ($shift && $shift->daily_hours) ? $shift->daily_hours : 8;
        
        // Calculate check-in type
        if ($record->check_in_time && !$manualCheckInType) {
            // Handle date properly
            $recordDate = $record->date instanceof Carbon ? $record->date->format('Y-m-d') : $record->date;
            
            // Create shift start time in Khartoum timezone
            $shiftStartTime = Carbon::parse($recordDate . ' ' . $shiftStart, $tz);
            
            // Get actual check-in time and ensure it's in the same timezone
            $actualCheckIn = $record->check_in_time instanceof Carbon 
                ? $record->check_in_time->setTimezone($tz) 
                : Carbon::parse($record->check_in_time)->setTimezone($tz);

            // ورديات الليل: بصمة في جهة الصباح (وقتها <= نهاية الوردية)
            // تتبع بداية مساء اليوم السابق لا مساء نفس اليوم،
            // حتى يُحسب التأخير وزمن السماح لوردية الليل مثل غيرها
            // (بصمة 00:04 لسهرة 21:00-08:00 متأخرة لا "مبكر").
            if ($shift && ($shift->is_overnight || $shiftEnd < $shiftStart)) {
                if ($actualCheckIn->format('H:i:s') <= $shiftEnd) {
                    $shiftStartTime->subDay();
                }
            }
            
            // Compare times - diffInMinutes from shiftStart to actual gives positive if late
            $delayMinutes = $shiftStartTime->diffInMinutes($actualCheckIn);
            
            if ($actualCheckIn->lt($shiftStartTime)) {
                $record->check_in_type = 'early';
                $record->check_in_delay_minutes = 0;
            } elseif ($delayMinutes <= $allowedDelayMinutes) {
                $record->check_in_type = 'on_time';
                $record->check_in_delay_minutes = 0;
            } else {
                $record->check_in_type = 'late';
                $record->check_in_delay_minutes = $delayMinutes;
                $record->has_delay = true;
            }
        }
        
        // Check if absence rules are enabled (controls deductions & warnings)
        $rulesEnabled = $attendanceSettings['absence_rules_enabled'] ?? false;
        
        // Count late arrivals in the month (for deduction and warning thresholds)
        $recordDate = $record->date instanceof Carbon ? $record->date : Carbon::parse($record->date);
        $monthStart = $recordDate->copy()->startOfMonth();
        $monthEnd = $recordDate->copy()->endOfMonth();
        
        $lateCount = AttendanceRecord::where('employee_id', $record->employee_id)
            ->whereBetween('date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->where('has_delay', true)
            ->where('delay_excused', false)
            ->count();
        
        // Deductions & warnings only apply when rules are enabled
        if ($rulesEnabled) {
            // Calculate deduction if late and threshold reached
            if ($record->has_delay && !$record->delay_excused && $record->check_in_delay_minutes > $allowedDelayMinutes) {
                // Only deduct if late count >= delay_before_deduction threshold
                if ($lateCount >= $delayBeforeDeduction) {
                    $baseSalary = $employee->base_salary ?? 0;
                    $positionAllowance = $employee->position_allowance ?? 0;
                    $transportAllowance = $employee->transport_allowance ?? 0;
                    $housingAllowance = $employee->housing_allowance ?? 0;
                    $foodAllowance = $employee->food_allowance ?? 0;
                    $grossSalary = $baseSalary + $positionAllowance + $transportAllowance + $housingAllowance + $foodAllowance;
                    
                    $salary = $grossSalary > 0 ? $grossSalary : 1000;
                    $hourlyRate = $salary / 240;
                    $deductionMinutes = $record->check_in_delay_minutes - $allowedDelayMinutes;
                    $record->delay_deduction = round($hourlyRate * ($deductionMinutes / 60) * ($lateDeductionPercent / 100), 2);
                }
            }
            
            // Issue warning if late count >= delay_before_warning threshold
            if ($record->has_delay && !$record->delay_excused && $lateCount >= $delayBeforeWarning && !$record->warning_issued) {
                $record->warning_issued = true;
                
                $warningDate = $record->date instanceof Carbon ? $record->date->toDateString() : Carbon::parse($record->date)->toDateString();
                
                $warning = Warning::create([
                    'employee_id' => $record->employee_id,
                    'type' => 'تأخير متكرر',
                    'reason' => 'تأخر ' . $lateCount . ' مرات خلال الشهر',
                    'date' => $warningDate,
                    'status' => 'active',
                    'created_by' => auth()->id(),
                ]);
                
                $record->warning_id = $warning->id;

                // دفع فوري للجوال: إنذار تأخير متكرر (المصدر: النظام تلقائياً)
                \App\Services\FirebaseService::notifyEmployee(
                    $employee,
                    'warning',
                    '⚠️ إنذار تأخير متكرر',
                    "تم إنذارك بسبب التأخر المتكرر ({$lateCount} مرات خلال الشهر) — صدر من النظام تلقائياً",
                    ['warning_id' => $warning->id, 'record_id' => $record->id]
                );
            }
        }

        // Send WhatsApp notifications after deduction is calculated
        if ($record->has_delay) {
            $recordDateStr = $record->date instanceof Carbon ? $record->date->format('Y-m-d') : $record->date;
            try {
                $whatsapp = new \App\Services\WhatsAppService();
                // Employee notification with deduction amount
                $whatsapp->sendLateArrivalNotification($employee, $recordDateStr, $record->check_in_delay_minutes, $record->delay_deduction ?? 0);
                // Admin notification
                $whatsapp->notifyAdminLate($employee, $recordDateStr, $record->check_in_delay_minutes);
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error('WhatsApp notification error: ' . $e->getMessage());
            }

            // دفع فوري للجوال: تم تسجيل حضور متأخر اليوم + مبلغ الخصم
            $lateMins = (int) $record->check_in_delay_minutes;
            $lateDed = number_format((float) ($record->delay_deduction ?? 0), 2);
            $lateMsg = "تم تسجيل حضور متأخر اليوم ({$lateMins} دقيقة)";
            if ((float) ($record->delay_deduction ?? 0) > 0) {
                $lateMsg .= " وخصم {$lateDed} جنيه";
            }
            \App\Services\FirebaseService::notifyEmployee(
                $employee,
                'late',
                '⏰ حضور متأخر اليوم',
                $lateMsg,
                ['record_id' => $record->id, 'date' => $recordDateStr]
            );
        }

        // Calculate check-out type (always runs, not a deduction).
        // حالة الانصراف من أقرب زمن انصراف وردية: للموظف بلا وردية مسندة
        // تُطابَق بصمة الانصراف مع أقرب نهاية وردية (نفس قاعدة الحضور).
        if ($record->check_out_time && !$manualCheckOutType) {
            $recordDate = $record->date instanceof Carbon ? $record->date->format('Y-m-d') : $record->date;

            $shiftEndTime = Carbon::parse($recordDate . ' ' . $shiftEnd, $tz);

            if ($shiftFromFallback) {
                // أقرب لحظة نهاية فعلية بتاريخها الصحيح (أمس/اليوم/الغد)
                $probeOut = $record->check_out_time instanceof Carbon
                    ? $record->check_out_time->setTimezone($tz)
                    : Carbon::parse($record->check_out_time)->setTimezone($tz);
                $matchedEnd = WorkShift::matchEndDateTime($probeOut, $tz);
                if ($matchedEnd) {
                    $shiftEndTime = $matchedEnd;
                } elseif ($shift && ($shift->is_overnight || $shiftEnd < $shiftStart)) {
                    $shiftEndTime->addDay();
                }
            } else {
                // For overnight shifts: if end_time < start_time, the shift ends the next day
                if ($shift && ($shift->is_overnight || $shiftEnd < $shiftStart)) {
                    $shiftEndTime->addDay();
                }
            }
            
            $actualCheckOut = $record->check_out_time instanceof Carbon 
                ? $record->check_out_time->setTimezone($tz) 
                : Carbon::parse($record->check_out_time)->setTimezone($tz);
            
            $earlyMinutes = $actualCheckOut->diffInMinutes($shiftEndTime);

            // زمن السماح للانصراف = نفس زمن التأخير المسموح، ويُطبَّق على كل الورديات:
            // الخروج قبل النهاية بمدة ضمن السماح يُحسب في الوقت لا انصرافاً مبكراً.
            $checkOutGrace = $allowedDelayMinutes;
            $earlyThreshold = $shiftEndTime->copy()->subMinutes($checkOutGrace);

            if ($actualCheckOut->lt($earlyThreshold)) {
                $record->check_out_type = 'early';
                $record->check_out_early_minutes = $earlyMinutes;

                // Early leave deduction only when rules enabled (beyond the grace)
                if ($rulesEnabled && !$record->check_out_excused) {
                    $baseSalary = $employee->base_salary ?? 0;
                    $positionAllowance = $employee->position_allowance ?? 0;
                    $transportAllowance = $employee->transport_allowance ?? 0;
                    $housingAllowance = $employee->housing_allowance ?? 0;
                    $foodAllowance = $employee->food_allowance ?? 0;
                    $grossSalary = $baseSalary + $positionAllowance + $transportAllowance + $housingAllowance + $foodAllowance;

                    $salary = $grossSalary > 0 ? $grossSalary : 1000;
                    $hourlyRate = $salary / 240;
                    $beyondGrace = max(0, $record->check_out_early_minutes - $checkOutGrace);
                    $record->early_leave_deduction = round($hourlyRate * ($beyondGrace / 60), 2);
                }
            } elseif ($actualCheckOut->gt($shiftEndTime)) {
                $record->check_out_type = 'late';
            } else {
                $record->check_out_type = 'on_time';
            }
        }
        
        // Calculate worked hours (always runs).
        // سقف 24 ساعة للجلسة الواحدة: إغلاق حضور قديم مفتوح منذ أيام ببصمة
        // اليوم كان يعطي آلاف الساعات فيتجاوز decimal(5,2) ويسبب خطأ 500.
        if ($record->check_in_time && $record->check_out_time) {
            $checkIn = $record->check_in_time instanceof Carbon
                ? $record->check_in_time->setTimezone($tz)
                : Carbon::parse($record->check_in_time)->setTimezone($tz);
            $checkOut = $record->check_out_time instanceof Carbon
                ? $record->check_out_time->setTimezone($tz)
                : Carbon::parse($record->check_out_time)->setTimezone($tz);
            if ($checkOut->gt($checkIn)) {
                $worked = $checkIn->diffInMinutes($checkOut);
                $record->worked_hours = round(min($worked / 60, 24), 2);
            } else {
                $record->worked_hours = 0;
            }
        }
        $record->expected_hours = $expectedHours;
        
        // Calculate total deduction (absence_deduction always included, delay/early only if rules enabled)
        $record->total_deduction = ($record->delay_deduction ?? 0) + ($record->early_leave_deduction ?? 0) + ($record->absence_deduction ?? 0);
        
        $record->save();
    }

    // Calculate absences for employees with shifts
    public function calculateAbsencesForPeriod($fromDate, $toDate)
    {
        $tz = 'Africa/Khartoum';
        
        // Get attendance settings
        $settings = Setting::where('key', 'attendance')->first();
        $attendanceSettings = $settings ? $settings->value : [];
        $absenceAfterMinutes = isset($attendanceSettings['absence_after_minutes']) 
            ? (int) $attendanceSettings['absence_after_minutes'] 
            : 60;
        
        $employees = Employee::where(function($q) {
            $q->whereNotNull('work_shift_id')
              ->orWhereNotNull('rotation_shift_ids')
              ->orWhereNotNull('rotation_group_id');
        })->with('workShift', 'leaves', 'rotationGroup')->get();

        // تحميل البيانات مرة واحدة بدل استعلام لكل موظف وكل يوم
        // (كان هذا هو السبب الرئيسي في بطء استجابة المزامنة).
        $shifts = WorkShift::all()->keyBy('id');
        $employeeIds = $employees->pluck('id')->all();

        $recordsByEmpDate = [];
        if (!empty($employeeIds)) {
            foreach (AttendanceRecord::whereIn('employee_id', $employeeIds)
                ->whereBetween('date', [$fromDate, $toDate])
                ->select('employee_id', 'date', 'check_in_time', 'check_out_time', 'is_absent')
                ->get() as $rec) {
                $recDate = $rec->date instanceof Carbon ? $rec->date->toDateString() : substr((string) $rec->date, 0, 10);
                $recordsByEmpDate[$rec->employee_id . '|' . $recDate] = $rec;
            }
        }

        $travelByEmpDate = [];
        if (!empty($employeeIds)) {
            foreach (\App\Models\TravelRequest::whereIn('employee_id', $employeeIds)
                ->where('status', 'approved')
                ->where('from_date', '<=', $toDate)
                ->where('to_date', '>=', $fromDate)
                ->select('employee_id', 'from_date', 'to_date')
                ->get() as $travel) {
                $start = Carbon::parse($travel->from_date)->startOfDay();
                $end = Carbon::parse($travel->to_date)->endOfDay();
                for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
                    $travelByEmpDate[$travel->employee_id . '|' . $d->toDateString()] = true;
                }
            }
        }

        // أيام فيها بصمة للموظف (بتوقيت الخرطوم) — البصمة دليل حضور ولو
        // استُهلكت كانصراف لجلسة اليوم السابق، فلا يُحتسب ذلك اليوم غياباً.
        $logDatesByEmployee = [];
        try {
            $rows = AttendanceDeviceLog::where('timestamp', '>=', $fromDate . ' 00:00:00')
                ->where('timestamp', '<=', $toDate . ' 23:59:59')
                ->select('device_user_id', 'timestamp')
                ->get();
            foreach ($rows as $r) {
                $d = Carbon::parse($r->timestamp)->setTimezone($tz)->format('Y-m-d');
                $key = trim((string) $r->device_user_id);
                if ($key === '') continue;
                $logDatesByEmployee[$key][$d] = true;
                if (is_numeric($key)) {
                    $logDatesByEmployee[(string) (int) $key][$d] = true;
                }
            }
        } catch (\Exception $e) {
            $logDatesByEmployee = [];
        }

        $processed = 0;
        $alreadyAbsent = 0;

        foreach ($employees as $employee) {
            // Get effective shift for the first day to check basic shift validity
            $effectiveShiftId = $employee->getEffectiveShiftForDate($fromDate);
            $shift = $effectiveShiftId ? ($shifts->get($effectiveShiftId) ?: $employee->workShift) : $employee->workShift;
            if (!$shift || !$shift->week_days || !is_array($shift->week_days)) continue;

            $workDays = $shift->week_days;
            $dailyHours = $shift->daily_hours ?? 8;
            $startDate = Carbon::parse($fromDate);
            $endDate = Carbon::parse($toDate);

            for ($date = $startDate->copy(); $date->lte($endDate); $date->addDay()) {
                // Get effective shift for this specific date (supports rotation)
                $dayShiftId = $employee->getEffectiveShiftForDate($date);
                $dayShift = $dayShiftId ? ($shifts->get($dayShiftId) ?: $shift) : $shift;
                if (!$dayShift || !$dayShift->week_days || !is_array($dayShift->week_days)) continue;

                $dayOfWeek = (int) $date->format('w'); // 0=Sunday, 6=Saturday
                if (!in_array($dayOfWeek, $dayShift->week_days)) continue;

                $dateStr = $date->format('Y-m-d');

                // Skip if employee has approved leave covering this day
                $activeLeave = $employee->leaves->first(function($leave) use ($dateStr) {
                    return $leave->status === 'approved'
                        && $leave->from_date->format('Y-m-d') <= $dateStr
                        && $leave->to_date->format('Y-m-d') >= $dateStr;
                });
                if ($activeLeave) continue;

                // Skip if employee has approved travel mission covering this day
                if (isset($travelByEmpDate[$employee->id . '|' . $dateStr])) continue;

                // Skip if employee is not working this day (rotation group)
                if (!$employee->isWorkingOnDate($date)) continue;

                // Find existing attendance record
                $record = $recordsByEmpDate[$employee->id . '|' . $dateStr] ?? null;

                if ($record) {
                    if ($record->check_in_time || $record->check_out_time) continue;
                    if ($record->is_absent) {
                        $alreadyAbsent++;
                        continue;
                    }
                }

                // لا غياب مع وجود بصمة في هذا اليوم — حتى لو سُجِّلت انصرافاً
                // لجلسة اليوم السابق (مثلاً انصراف 8 صباحاً لحضور 9 مساءً).
                $empDeviceKey = trim((string) ($employee->device_user_id ?? ''));
                if ($empDeviceKey !== '' && isset($logDatesByEmployee[$empDeviceKey][$dateStr])) {
                    continue;
                }

                // Check if we're still within the absence grace period
                // Only mark absent if current time is past shift start + absence_after_minutes
                $now = Carbon::now($tz);
                $shiftStartTime = Carbon::parse($dateStr . ' ' . $dayShift->start_time, $tz);
                $absenceDeadline = $shiftStartTime->copy()->addMinutes($absenceAfterMinutes);
                
                // For past dates, always mark absent. For today, check the deadline.
                if ($dateStr === $now->format('Y-m-d') && $now->lt($absenceDeadline)) {
                    continue; // Still within grace period for today
                }

                // Calculate absence deduction
                $baseSalary = (float) ($employee->base_salary ?? 0);
                $positionAllowance = (float) ($employee->position_allowance ?? 0);
                $transportAllowance = (float) ($employee->transport_allowance ?? 0);
                $housingAllowance = (float) ($employee->housing_allowance ?? 0);
                $foodAllowance = (float) ($employee->food_allowance ?? 0);
                $grossSalary = $baseSalary + $positionAllowance + $transportAllowance + $housingAllowance + $foodAllowance;
                $salary = $grossSalary > 0 ? $grossSalary : 1000;
                $hourlyRate = $salary / 240;
                $absenceDeduction = round($hourlyRate * $dailyHours, 2);

                $absenceAttributes = [
                    'is_absent' => true,
                    'absence_days' => 1,
                    'absence_deduction' => $absenceDeduction,
                    'absence_excused' => false,
                    'expected_hours' => $dailyHours,
                    'total_deduction' => $absenceDeduction,
                ];

                // جدول attendance_records بلا مفتاح فريد (يسمح بعدة جلسات في اليوم)،
                // لذلك لا نستخدم updateOrCreate هنا حتى لا ننشئ صف غياب مكرراً.
                if ($record) {
                    AttendanceRecord::where('id', $record->id)->update($absenceAttributes);
                } else {
                    AttendanceRecord::create(array_merge([
                        'employee_id' => $employee->id,
                        'date' => $dateStr,
                    ], $absenceAttributes));
                }

                $processed++;

                // Admin notification for absence
                try {
                    $whatsapp = new \App\Services\WhatsAppService();
                    $whatsapp->notifyAdminAbsence($employee, $dateStr);
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::error('WhatsApp admin notification error: ' . $e->getMessage());
                }
            }
        }

        return ['new' => $processed, 'existing' => $alreadyAbsent, 'total' => $processed + $alreadyAbsent];
    }

    public function calculateAbsences(Request $request)
    {
        $fromDate = $request->from_date ?? now()->startOfMonth()->format('Y-m-d');
        $toDate = $request->to_date ?? now()->format('Y-m-d');
        $result = $this->calculateAbsencesForPeriod($fromDate, $toDate);
        $total = $result['total'];
        $new = $result['new'];
        $existing = $result['existing'];
        $message = $total > 0
            ? "تم احتساب $total غياب" . ($new > 0 ? " ($new جديد، $existing مسبقاً)" : " (مسبقاً)")
            : "لم يتم احتساب أي غياب";
        return response()->json([
            'message' => $message,
            'absences_count' => $total,
            'new_absences' => $new,
            'existing_absences' => $existing,
        ]);
    }

    // Process attendance from device logs
    public function processFromDeviceLogs(Request $request)
    {
        $fromDate = $request->from_date ?? now()->startOfMonth()->format('Y-m-d');
        $toDate = $request->to_date ?? now()->format('Y-m-d');
        $employeeId = $request->employee_id;
        $deviceId = $request->device_id;

        // Get settings
        $settings = Setting::where('key', 'attendance')->first();
        $attendanceSettings = $settings ? $settings->value : [];
        $allowedDelayMinutes = $attendanceSettings['allowed_delay_minutes'] ?? 5;
        $fingerprintMode = $attendanceSettings['fingerprint_mode'] ?? 'auto_in_out';

        // قفل يمنع معالجة نفس البصمات مرتين عند الضغط على زر المزامنة أكثر من مرة،
        // أو عند تزامن الزر مع المهمة المجدولة attendance:auto.
        $lock = Cache::lock('attendance:process-logs', 120);

        return $lock->block(30, function () use (
            $fromDate, $toDate, $employeeId, $deviceId,
            $allowedDelayMinutes, $fingerprintMode
        ) {
            $query = AttendanceDeviceLog::where('timestamp', '>=', $fromDate . ' 00:00:00')
                ->where('timestamp', '<=', $toDate . ' 23:59:59')
                ->whereNull('processed_at');

            if ($employeeId) {
                $query->where('device_user_id', $employeeId);
            }

            if ($deviceId) {
                $query->where('device_id', $deviceId);
            }

            $logs = $query->orderBy('timestamp')->get();

            if ($logs->isEmpty()) {
                return $this->emptyProcessResult();
            }

            // حجز البصمات فوراً قبل إنشاء السجلات: أي طلب آخر سيرى processed_at
            // غير فارغ فيتخطاها، حتى لو تعذر الحصول على القفل لأي سبب.
            $claimedIds = $this->claimDeviceLogs($logs);
            if (empty($claimedIds)) {
                return $this->emptyProcessResult('لا توجد بصمات جديدة للمعالجة');
            }
            $logs = $logs->whereIn('id', $claimedIds)->values();

            $response = $fingerprintMode === 'auto_in_out'
                ? $this->processAutoInOut($logs, $fromDate, $toDate, $allowedDelayMinutes)
                : $this->processLegacyMode($logs, $fromDate, $toDate, $allowedDelayMinutes);

            // البصمات التي لم يُعثر لها على موظف تُعاد ل حالة "غير معالَجة"
            // لتُعالَج بعد تصحيح رقم البصمة في بطاقة الموظف.
            $this->releaseUnmatchedLogs($response);

            return $response;
        }) ?? $this->emptyProcessResult('المزامنة جارية بالفعل، أعد المحاولة بعد قليل');
    }

    private function emptyProcessResult($message = null)
    {
        $data = [
            'processed' => 0,
            'absences_marked' => 0,
            'records' => [],
            'unmatched' => [],
        ];
        if ($message) {
            $data['message'] = $message;
        }
        return response()->json($data);
    }

    /**
     * تعليم البصمات كمعالَجة بشكل ذري قبل إنشاء أي سجل حضور.
     * يُرجع معرّفات البصمات التي حصل عليها هذا الطلب فعلاً.
     */
    private function claimDeviceLogs($logs)
    {
        $claimedIds = [];
        $now = now()->toDateTimeString();

        foreach (array_chunk($logs->pluck('id')->all(), 50) as $chunk) {
            $availableIds = DB::table('attendance_device_logs')
                ->whereIn('id', $chunk)
                ->whereNull('processed_at')
                ->pluck('id')
                ->all();

            if (empty($availableIds)) {
                continue;
            }

            $claimedIds = array_merge(
                $claimedIds,
                $this->setProcessedAt($availableIds, $now, true)
            );
        }

        return $claimedIds;
    }

    /**
     * تحديث processed_at مع حماية من قواعد البيانات التي ما زال عمود timestamp
     * فيها يحمل ON UPDATE CURRENT_TIMESTAMP (يغيّر وقت البصمة عند أي تحديث).
     */
    private function setProcessedAt(array $ids, $value, bool $onlyNull = true): array
    {
        $updatedIds = [];

        foreach (array_chunk($ids, 50) as $chunk) {
            try {
                $query = DB::table('attendance_device_logs')->whereIn('id', $chunk);
                if ($onlyNull) {
                    $query->whereNull('processed_at');
                }
                $query->update(['processed_at' => $value]);
                $updatedIds = array_merge($updatedIds, $chunk);
            } catch (\Throwable $e) {
                // تحديث صفّ صفّ يتجنب تصادم عدة صفوف على نفس الطابع الزمني
                foreach ($chunk as $id) {
                    try {
                        $one = DB::table('attendance_device_logs')->where('id', $id);
                        if ($onlyNull) {
                            $one->whereNull('processed_at');
                        }
                        if ($one->update(['processed_at' => $value]) > 0) {
                            $updatedIds[] = $id;
                        }
                    } catch (\Throwable $ignored) {
                        \Illuminate\Support\Facades\Log::warning('Could not mark device log processed: ' . $id);
                    }
                }
            }
        }

        return $updatedIds;
    }

    /**
     * إعادة البصمات غير المطابقة لموظف إلى حالة "غير معالَجة".
     */
    private function releaseUnmatchedLogs($response)
    {
        if (!method_exists($response, 'getData')) {
            return;
        }

        $data = $response->getData(true);
        $ids = [];
        foreach ($data['unmatched'] ?? [] as $unmatched) {
            $ids = array_merge($ids, $unmatched['log_ids'] ?? []);
        }

        if (empty($ids)) {
            return;
        }

        $this->setProcessedAt($ids, null, false);
    }
    
    /**
     * مطابقة بصمة الجهاز مع موظف — متسامحة مع المسافات والأصفار البادئة
     * (مثل "001" مقابل "1") وتشمل الموظفين المحذوفين حتى تظهر أسماؤهم.
     */
    private function findEmployeeByDeviceUserId($deviceUserId)
    {
        $id = trim((string) $deviceUserId);
        if ($id === '') {
            return null;
        }
        $q = Employee::withTrashed()->where('device_user_id', $id);
        // رقم بصمة بصيغة مختلفة لنفس الموظف (أصفار بادئة)
        if (is_numeric($id)) {
            $normalized = (string) (int) $id;
            if ($normalized !== $id) {
                $q->orWhere('device_user_id', $normalized);
            }
        }
        return $q->first();
    }

    // Smart fingerprint mode: كل بصمة تعاكس نوع آخر بصمة سجّلها الموظف،
    // بغض النظر عن اليوم أو الفاصل الزمني: انصراف → حضور → انصراف ...
    private function processAutoInOut($logs, $fromDate, $toDate, $allowedDelayMinutes)
    {
        $tz = 'Africa/Khartoum';
        $results = [];
        $processedLogIds = [];
        $manualStates = $this->getAllManualPunchStates();
        $consumedManualStates = [];
        
        // Group by employee
        $logsByEmployee = $logs->groupBy('device_user_id');
        // بصمات لم يُعثر لها على موظف (أسماء لا تظهر) تُجمَع هنا للتبليغ عنها
        // ولا تُعلَّم كمعالَجة حتى يمكن إصلاح الربط وإعادة تشغيل المعالجة
        $unmatched = [];

        foreach ($logsByEmployee as $deviceUserId => $employeeLogs) {
            $employee = $this->findEmployeeByDeviceUserId($deviceUserId);
            if (!$employee) {
                $times = $employeeLogs->map(fn($l) => Carbon::parse($l->timestamp)->setTimezone($tz)->toDateTimeString());
                $unmatched[] = [
                    'device_user_id' => (string) $deviceUserId,
                    'punches' => $employeeLogs->count(),
                    'first_punch' => $times->min(),
                    'last_punch' => $times->max(),
                    'log_ids' => $employeeLogs->pluck('id')->all(),
                ];
                continue;
            }
            
            // كل بصمات الموظف داخل النافذة مرتبة من الأقدم للأحدث
            $windowLogs = $employeeLogs->filter(function ($log) use ($tz, $fromDate, $toDate) {
                $d = Carbon::parse($log->timestamp)->setTimezone($tz)->format('Y-m-d');
                return $d >= $fromDate && $d <= $toDate;
            })->sortBy(fn($log) => $log->timestamp)->values();

            foreach ($employeeLogs as $log) {
                $d = Carbon::parse($log->timestamp)->setTimezone($tz)->format('Y-m-d');
                if ($d < $fromDate || $d > $toDate) {
                    $processedLogIds[] = $log->id;
                }
            }

            // تحديد نوع آخر بصمة سابقة للموظف:
            // التعديل اليدوي هو المرجع إن وُجد (انصراف → البصمة التالية حضور، والعكس)،
            // وإلا نقارن أكبر وقت انصراف بأكبر وقت حضور من كل سجلاته.
            $manualState = $manualStates[(string) $employee->id] ?? null;
            if ($manualState) {
                $lastWasOut = $manualState['type'] === 'out';
            } else {
                // آخر بصمة فعلية تُقرأ من أحدث وقت لا من max() النصي.
                $lastIn = AttendanceRecord::where('employee_id', $employee->id)
                    ->whereNotNull('check_in_time')->orderBy('check_in_time', 'desc')->value('check_in_time');
                $lastOut = AttendanceRecord::where('employee_id', $employee->id)
                    ->whereNotNull('check_out_time')->orderBy('check_out_time', 'desc')->value('check_out_time');

                // لا توجد بصمات سابقة → أول بصمة تكون حضوراً.
                $lastWasOut = true;
                if ($lastIn || $lastOut) {
                    $lastWasOut = (bool) $lastOut && (!$lastIn || strtotime($lastOut) >= strtotime($lastIn));
                }
            }

            // كل بصمة تُعاكِس سابقتها: لا تجاهل للفاصل الزمني ولا لل اليوم.
            foreach ($windowLogs as $punch) {
                $punchTime = Carbon::parse($punch->timestamp)->setTimezone($tz);
                $punchDate = $punchTime->format('Y-m-d');
                $processedLogIds[] = $punch->id;

                if ($lastWasOut) {
                    // آخر بصمة كانت انصرافاً → هذه حضور (جلسة جديدة)
                    $record = AttendanceRecord::create([
                        'employee_id' => $employee->id,
                        'date' => $punchDate,
                        'check_in_time' => $punchTime,
                    ]);
                    $this->calculateDeductions($record);
                    $results[] = $record;
                    $lastWasOut = false;
                    continue;
                }

                // آخر بصمة كانت حضوراً → هذه انصراف: نُغلق أحدث جلسة مفتوحة
                // (قد تكون من أي يوم سابق، بغض النظر عن الزمن).
                $openRecord = AttendanceRecord::where('employee_id', $employee->id)
                    ->whereNotNull('check_in_time')
                    ->whereNull('check_out_time')
                    ->where(function ($q) {
                        $q->where('is_absent', false)->orWhereNull('is_absent');
                    })
                    ->where('check_in_time', '<=', $punchTime->toDateTimeString())
                    ->orderBy('check_in_time', 'desc')
                    ->first();

                if ($openRecord) {
                    $openRecord->check_out_time = $punchTime;
                    $openRecord->save();
                    $this->calculateDeductions($openRecord);
                    $results[] = $openRecord;
                } else {
                    // لا توجد جلسة مفتوحة (بيانات قديمة غير متسقة) — نسجّل كحضور
                    // حتى لا نفقد البصمة، وتكون البصمة التالية انصرافاً.
                    $record = AttendanceRecord::create([
                        'employee_id' => $employee->id,
                        'date' => $punchDate,
                        'check_in_time' => $punchTime,
                    ]);
                    $this->calculateDeductions($record);
                    $results[] = $record;
                }
                $lastWasOut = true;
            }

            // استُهلك التعديل اليدوي في تحديد نوع البصمة التالية؛ ما بعدها
            // يعود للقاعدة الطبيعية: كل بصمة تعاكس التي قبلها.
            if ($manualState) {
                $consumedManualStates[] = $employee->id;
            }
        }
        
        // Mark all processed logs (ignore unique constraint conflicts from concurrent sync)
        if (!empty($processedLogIds)) {
            $now = now()->toDateTimeString();
            foreach (array_chunk($processedLogIds, 50) as $chunk) {
                try {
                    DB::table('attendance_device_logs')
                        ->whereIn('id', $chunk)
                        ->whereNull('processed_at')
                        ->update(['processed_at' => $now]);
                } catch (\Exception $e) {
                    \Log::error('Failed to mark device logs as processed: ' . $e->getMessage());
                }
            }
        }

        $this->clearManualPunchStates($consumedManualStates);

        $absencesResult = $this->calculateAbsencesForPeriod($fromDate, $toDate);
        
        return response()->json([
            'processed' => count($results),
            'absences_marked' => $absencesResult['total'],
            'records' => $results,
            // بصمات جهاز بلا موظف مطابق (أسماء لا تظهر) — تُترك غير معالَجة
            // حتى يُصلَح رقم البصمة في بطاقة الموظف ثم تُعاد المعالجة
            'unmatched' => $unmatched,
        ]);
    }
    
    // Legacy mode: first record per day = check-in, last = check-out
    private function processLegacyMode($logs, $fromDate, $toDate, $allowedDelayMinutes)
    {
        $processedLogIds = [];
        $unmatched = [];
        
        $groupedLogs = $logs->groupBy(function($log) {
            return $log->device_user_id . '_' . Carbon::parse($log->timestamp)->format('Y-m-d');
        });
        
        $results = [];
        
        foreach ($groupedLogs as $key => $userLogs) {
            $parts = explode('_', $key);
            $deviceUserId = $parts[0];
            $date = $parts[1];
            
            $employee = $this->findEmployeeByDeviceUserId($deviceUserId);
            if (!$employee) {
                $unmatched[] = [
                    'device_user_id' => (string) $deviceUserId,
                    'punches' => $userLogs->count(),
                    'date' => $date,
                    'log_ids' => $userLogs->pluck('id')->all(),
                ];
                continue;
            }
            
            $sortedLogs = $userLogs->sortBy(fn($log) => $log->timestamp);
            
            $firstLog = $sortedLogs->first();
            $lastLog = $sortedLogs->last();
            
            $checkIn = $firstLog;
            $checkOut = ($sortedLogs->count() > 1) ? $lastLog : null;
            
            if ($checkOut && $checkIn && Carbon::parse($checkOut->timestamp)->lt(Carbon::parse($checkIn->timestamp))) {
                $checkOut = null;
            }
            
            $record = AttendanceRecord::updateOrCreate(
                ['employee_id' => $employee->id, 'date' => $date],
                [
                    'check_in_time' => $checkIn ? Carbon::parse($checkIn->timestamp)->setTimezone('Africa/Khartoum') : null,
                    'check_out_time' => $checkOut ? Carbon::parse($checkOut->timestamp)->setTimezone('Africa/Khartoum') : null,
                ]
            );
            
            $this->calculateDeductions($record);
            $results[] = $record;
            $processedLogIds = array_merge($processedLogIds, $userLogs->pluck('id')->toArray());
        }
        
        // Mark all processed logs
        if (!empty($processedLogIds)) {
            $now = now()->toDateTimeString();
            foreach (array_chunk($processedLogIds, 50) as $chunk) {
                try {
                    DB::table('attendance_device_logs')
                        ->whereIn('id', $chunk)
                        ->whereNull('processed_at')
                        ->update(['processed_at' => $now]);
                } catch (\Exception $e) {
                    \Log::error('Failed to mark device logs as processed (legacy): ' . $e->getMessage());
                }
            }
        }
        
        // Post-process overnight shifts
        $employeeIds = array_unique(array_map(fn($r) => $r->employee_id, $results));
        foreach ($employeeIds as $empId) {
            $empRecords = collect($results)->where('employee_id', $empId)->sortBy('date')->values();
            
            for ($i = 0; $i < $empRecords->count() - 1; $i++) {
                $current = $empRecords[$i];
                $next = $empRecords[$i + 1];
                
                if ($current->check_in_time && !$current->check_out_time && $next->check_in_time) {
                    $nextDate = $next->date instanceof Carbon ? $next->date->format('Y-m-d') : $next->date;
                    $currentDate = $current->date instanceof Carbon ? $current->date->format('Y-m-d') : $current->date;
                    
                    $currentDateObj = Carbon::parse($currentDate);
                    $nextDateObj = Carbon::parse($nextDate);
                    
                    if ($nextDateObj->diffInDays($currentDateObj) === 1) {
                        $nextCheckIn = $next->check_in_time;
                        $current->check_out_time = $nextCheckIn;
                        $current->save();
                        $next->check_in_time = null;
                        $next->check_out_time = null;
                        $next->save();
                        $this->calculateDeductions($current);
                    }
                }
            }
        }

        $absencesResult = $this->calculateAbsencesForPeriod($fromDate, $toDate);

        return response()->json([
            'processed' => count($results),
            'absences_marked' => $absencesResult['total'],
            'records' => $results,
            'unmatched' => $unmatched,
        ]);
    }

    // Get monthly report
    public function monthlyReport(Request $request)
    {
        $month = $request->month ?? now()->month;
        $year = $request->year ?? now()->year;
        $departmentId = $request->department_id;
        
        $query = AttendanceRecord::with(['employee.department'])
            ->whereMonth('date', $month)
            ->whereYear('date', $year);
        
        if ($departmentId) {
            $query->whereHas('employee', function($q) use ($departmentId) {
                $q->where('department_id', $departmentId);
            });
        }
        
        $records = $query->get();
        
        // Group by employee (day-based counts: multiple sessions per day count once)
        $dayOf = fn($r) => $r->date instanceof Carbon ? $r->date->format('Y-m-d') : (string) $r->date;
        $employeeStats = $records->groupBy('employee_id')->map(function($records, $employeeId) use ($dayOf) {
            $employee = $records->first()->employee;
            $byDay = $records->groupBy($dayOf);

            return [
                'employee_id' => $employeeId,
                'employee_name' => $employee->name,
                'department' => $employee->department?->name,
                'total_days' => $byDay->count(),
                'present_days' => $byDay->filter(fn($rows) => $rows->contains(fn($r) => !empty($r->check_in_time)))->count(),
                'absent_days' => $byDay->filter(fn($rows) => $rows->contains(fn($r) => $r->is_absent))->count(),
                'late_days' => $byDay->filter(fn($rows) => $rows->contains(fn($r) => $r->check_in_type === 'late'))->count(),
                'early_days' => $byDay->filter(fn($rows) => $rows->contains(fn($r) => $r->check_in_type === 'early'))->count(),
                'on_time_days' => $byDay->filter(fn($rows) => $rows->contains(fn($r) => $r->check_in_type === 'on_time'))->count(),
                'total_delay_minutes' => $records->sum('check_in_delay_minutes'),
                'total_deduction' => $records->sum('total_deduction'),
                'deductions_applied' => $records->where('deduction_applied', true)->sum('total_deduction'),
                'warnings_issued' => $records->where('warning_issued', true)->count(),
            ];
        });
        
        return response()->json([
            'data' => $employeeStats->values(),
            'month' => $month,
            'year' => $year,
        ]);
    }
    
    public function recalculateAll(Request $request)
    {
        try {
            $month = $request->input('month', now()->month);
            $year = $request->input('year', now()->year);
            
            $records = AttendanceRecord::with('employee')
                ->whereMonth('date', $month)
                ->whereYear('date', $year)
                ->get();
            
            $recalculated = 0;
            $errors = [];
            
            foreach ($records as $record) {
                try {
                    if (!$record->employee) {
                        $errors[] = "Record #{$record->id}: No employee found";
                        continue;
                    }
                    $this->calculateDeductions($record);
                    $recalculated++;
                } catch (\Exception $e) {
                    $errors[] = "Record #{$record->id}: " . $e->getMessage();
                }
            }
            
            return response()->json([
                'message' => 'تم إعادة حساب ' . $recalculated . ' سجل',
                'recalculated' => $recalculated,
                'errors' => $errors,
            ]);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('RecalculateAll Error: ' . $e->getMessage());
            return response()->json(['error' => 'فشل إعادة الحساب: ' . $e->getMessage()], 500);
        }
    }

    // تصدير PDF لسجلات الحضور
    public function exportPdf(Request $request)
    {
        $fromDate = $request->from_date ?? now()->startOfMonth()->format('Y-m-d');
        $toDate = $request->to_date ?? now()->format('Y-m-d');
        
        $query = AttendanceRecord::with(['employee.attendanceDevice']);
        
        if ($request->employee_id) {
            $query->where('employee_id', $request->employee_id);
        }
        
        $records = $query->whereBetween('date', [$fromDate, $toDate])
            ->orderBy('date', 'desc')
            ->get();

        // عدد أيام العمل الفعلية في الفترة: اليوم يُحسب مرة واحدة إذا وُجدت بصمة
        // دخول أو خروج، ولا يُحسب يوم سُجِّل كغياب.
        $workingDaysQuery = AttendanceRecord::query();
        if ($request->employee_id) {
            $workingDaysQuery->where('employee_id', $request->employee_id);
        }
        $workingDays = $workingDaysQuery
            ->whereBetween('date', [$fromDate, $toDate])
            ->where(function ($q) {
                $q->whereNotNull('check_in_time')->orWhereNotNull('check_out_time');
            })
            ->where(function ($q) {
                $q->where('is_absent', false)->orWhereNull('is_absent');
            })
            ->distinct()
            ->count('date');

        // Build HTML table
        $html = '<html dir="rtl"><head><meta charset="UTF-8"><style>
            body { font-family: Arial, sans-serif; direction: rtl; }
            h1 { text-align: center; color: #333; }
            table { width: 100%; border-collapse: collapse; margin-top: 20px; }
            th { background: #4a5568; color: white; padding: 10px; border: 1px solid #ddd; }
            td { padding: 8px; border: 1px solid #ddd; text-align: center; }
            tr:nth-child(even) { background: #f9f9f9; }
            .late { color: #e53e3e; font-weight: bold; }
            .early { color: #3182ce; }
            .on-time { color: #38a169; }
            .header-info { text-align: center; margin-bottom: 10px; }
            .summary-box { text-align: center; margin-bottom: 18px; padding: 10px; background: #ebf8ff; border: 1px solid #90cdf4; border-radius: 6px; font-size: 15px; }
            .summary-box strong { color: #2b6cb0; font-size: 18px; }
        </style></head><body>';
        
        $orgSetting = \App\Models\Setting::where('key', 'organization')->first();
        $orgData = [];
        if ($orgSetting) {
            if (is_array($orgSetting->value)) {
                $orgData = $orgSetting->value;
            } elseif (is_string($orgSetting->value)) {
                $orgData = json_decode($orgSetting->value, true) ?? [];
            }
        }
        $orgName = $orgData['name'] ?? 'مؤسسة ITQAN HR';
        $html .= '<h1>' . $orgName . '</h1>';
        $html .= '<h2>تقرير سجلات الحضور والانصراف</h2>';
        $employeeLabel = '';
        if ($request->employee_id) {
            $employee = \App\Models\Employee::find($request->employee_id);
            if ($employee) {
                $employeeLabel = '<p><strong>الموظف:</strong> ' . $employee->name . '</p>';
            }
        }
        $html .= '<div class="header-info">' . $employeeLabel . '<p>من تاريخ: ' . $fromDate . ' | إلى تاريخ: ' . $toDate . '</p></div>';
        $html .= '<div class="summary-box">عدد أيام العمل في الفترة: <strong>' . $workingDays . '</strong> يوم'
            . ($request->employee_id ? ' (حسب حضور الموظف المحدد)' : '') . '</div>';

        $html .= '<table>';
        $html .= '<thead><tr>';
        $html .= '<th>#</th><th>اسم الموظف</th><th>رقم البصمة</th><th>التاريخ</th>';
        $html .= '<th>وقت الدخول</th><th>نوع الدخول</th><th>وقت الانصراف</th><th>نوع الانصراف</th>';
        $html .= '<th>دقائق التأخير</th><th>الخصم</th>';
        $html .= '</tr></thead><tbody>';
        
        $dayNames = ['الأحد', 'الإثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
        foreach ($records as $index => $record) {
            $checkInTypeClass = $record->check_in_type == 'late' ? 'late' : ($record->check_in_type == 'early' ? 'early' : 'on-time');
            $checkInLabel = $this->getTypeLabel($record->check_in_type);
            $checkOutLabel = $this->getTypeLabel($record->check_out_type);
            
            $checkInFormatted = '-';
            if ($record->check_in_time) {
                $dt = Carbon::parse($record->check_in_time);
                $checkInFormatted = $dayNames[$dt->dayOfWeek] . ' ' . $dt->format('d/m/Y H:i:s');
            }
            $checkOutFormatted = '-';
            if ($record->check_out_time) {
                $dt = Carbon::parse($record->check_out_time);
                $checkOutFormatted = $dayNames[$dt->dayOfWeek] . ' ' . $dt->format('d/m/Y H:i:s');
            }
            
            $html .= '<tr>';
            $html .= '<td>' . ($index + 1) . '</td>';
            $html .= '<td>' . ($record->employee->name ?? '-') . '</td>';
            $html .= '<td>' . ($record->employee->device_user_id ?? '-') . '</td>';
            $html .= '<td>' . ($record->date) . '</td>';
            $html .= '<td>' . $checkInFormatted . '</td>';
            $html .= '<td class="' . $checkInTypeClass . '">' . $checkInLabel . '</td>';
            $html .= '<td>' . $checkOutFormatted . '</td>';
            $html .= '<td>' . $checkOutLabel . '</td>';
            $html .= '<td>' . ($record->check_in_delay_minutes ?: '-') . '</td>';
            $html .= '<td>' . ($record->total_deduction > 0 ? number_format($record->total_deduction, 2) . ' SDG' : '-') . '</td>';
            $html .= '</tr>';
        }
        
        $html .= '</tbody></table>';
        $html .= '<p style="text-align:center; margin-top:30px; color:#666;">Generated: ' . now()->format('Y-m-d H:i:s') . '</p>';
        $html .= '</body></html>';
        
        return response($html, 200)
            ->header('Content-Type', 'text/html; charset=UTF-8');
    }

    /**
     * كشف الورديات: عدد أيام الحضور + عدد الورديات في الفترة، وورديات كل يوم.
     * اسم الوردية يُؤخذ من إسناد الموظف في ذلك اليوم أولاً، فإن لم يطابق وقت
     * البصمة يُستخدم أقرب حدّ (بداية للدخول / نهاية للخروج) بين الورديات.
     */
    public function exportShifts(Request $request)
    {
        $fromDate = $request->from_date ?? now()->startOfMonth()->format('Y-m-d');
        $toDate = $request->to_date ?? now()->format('Y-m-d');
        $employeeId = $request->employee_id;

        $html = '<html dir="rtl"><head><meta charset="UTF-8"><style>
            body { font-family: Arial, Tahoma, sans-serif; direction: rtl; padding: 20px; }
            h1 { text-align: center; color: #0f766e; font-size: 22px; margin-bottom: 4px; }
            h2 { text-align: center; font-size: 18px; margin: 0 0 12px; color: #333; }
            .header-info { text-align: center; color: #555; margin-bottom: 12px; }
            .summary { text-align: center; margin-bottom: 16px; padding: 12px; background: #f0fdfa; border: 1px solid #99f6e4; border-radius: 8px; font-size: 16px; }
            .summary strong { color: #0f766e; font-size: 20px; }
            table { width: 100%; border-collapse: collapse; }
            th { background: #ccfbf1; color: #0f766e; padding: 10px; border: 1px solid #ddd; }
            td { padding: 8px 10px; border: 1px solid #ddd; vertical-align: top; }
            tr:nth-child(even) td { background: #fafafa; }
            .shift { padding: 4px 0 6px; border-bottom: 1px dashed #ddd; }
            .shift:last-child { border-bottom: 0; }
            .shift-name { font-weight: bold; color: #0f766e; }
            .time { color: #555; font-size: 13px; margin-right: 12px; }
            .empty { color: #999; }
            .note { text-align: center; color: #666; margin-top: 20px; font-size: 12px; }
            @media print { @page { size: A4 portrait; } }
        </style></head><body>';

        $orgSetting = Setting::where('key', 'organization')->first();
        $orgData = $orgSetting ? (is_array($orgSetting->value) ? $orgSetting->value : (json_decode((string) $orgSetting->value, true) ?? [])) : [];
        $html .= '<h1>' . e($orgData['name'] ?? 'SCARLET HR') . '</h1>';
        $html .= '<h2>كشف الورديات</h2>';

        if (!$employeeId) {
            $html .= '<div class="summary">الرجاء اختيار الموظف أولاً</div></body></html>';
            return response($html, 200)->header('Content-Type', 'text/html; charset=UTF-8');
        }

        $employee = Employee::withTrashed()->find($employeeId);
        if (!$employee) {
            $html .= '<div class="summary">لم يتم العثور على الموظف</div></body></html>';
            return response($html, 200)->header('Content-Type', 'text/html; charset=UTF-8');
        }

        $tz = 'Africa/Khartoum';
        $records = AttendanceRecord::where('employee_id', $employee->id)
            ->where(function ($q) use ($fromDate, $toDate) {
                $q->whereBetween('date', [$fromDate, $toDate])
                    ->orWhereBetween('check_out_time', [$fromDate . ' 00:00:00', $toDate . ' 23:59:59']);
            })
            ->orderBy('date')
            ->get();

        $shiftsByDate = [];
        foreach ($records as $record) {
            $in = $record->check_in_time
                ? Carbon::parse($record->check_in_time)->setTimezone($tz)
                : null;
            $out = $record->check_out_time
                ? Carbon::parse($record->check_out_time)->setTimezone($tz)
                : null;
            if (!$in && !$out) {
                continue;
            }

            $anchor = $in ?: $out;
            $date = $anchor->toDateString();
            if ($date < $fromDate || $date > $toDate) {
                continue;
            }

            $boundary = $in ? 'start_time' : 'end_time';
            $inType = match ($record->check_in_type) {
                'late' => 'متأخر',
                'early' => 'مبكر',
                default => 'في الوقت',
            };
            $outType = match ($record->check_out_type) {
                'early' => 'مبكر',
                'late' => 'متأخر',
                default => 'في الوقت',
            };

            $shiftsByDate[$date][] = [
                'name' => $this->resolveShiftName($employee, $anchor, $boundary, $tz),
                'in' => $in ? $in->format('H:i') : null,
                'out' => $out ? $out->format('H:i') : null,
                'in_type' => $in ? $inType : null,
                'out_type' => $out ? $outType : null,
            ];
        }

        ksort($shiftsByDate);
        $presentDays = count($shiftsByDate);
        $shiftCount = array_sum(array_map('count', $shiftsByDate));

        $html .= '<div class="header-info">الموظف: <strong>' . e($employee->name) . '</strong> | من ' . e($fromDate) . ' إلى ' . e($toDate) . '</div>';
        $html .= '<div class="summary">عدد أيام الحضور: <strong>' . $presentDays . '</strong> يوم &nbsp;|&nbsp; عدد الورديات: <strong>' . $shiftCount . '</strong> وردية</div>';

        $dayNames = ['الأحد', 'الإثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
        $html .= '<table><thead><tr><th>اليوم</th><th>التاريخ</th><th>الورديات التي حضر وانصرف فيها</th></tr></thead><tbody>';

        for ($day = Carbon::parse($fromDate); $day->toDateString() <= $toDate; $day->addDay()) {
            $date = $day->toDateString();
            $html .= '<tr><td>' . $dayNames[$day->dayOfWeek] . '</td><td>' . $day->format('d/m/Y') . '</td><td>';
            $dayShifts = $shiftsByDate[$date] ?? [];
            if (empty($dayShifts)) {
                $html .= '<span class="empty">—</span>';
            } else {
                foreach ($dayShifts as $shift) {
                    $html .= '<div class="shift"><span class="shift-name">' . e($shift['name']) . '</span>';
                    if ($shift['in']) {
                        $html .= '<span class="time">دخول ' . e($shift['in']) . ' (' . e($shift['in_type']) . ')</span>';
                    }
                    if ($shift['out']) {
                        $html .= '<span class="time">خروج ' . e($shift['out']) . ' (' . e($shift['out_type']) . ')</span>';
                    }
                    $html .= '</div>';
                }
            }
            $html .= '</td></tr>';
        }

        $html .= '</tbody></table>';
        $html .= '<p class="note">تاريخ الطباعة: ' . now()->format('Y-m-d H:i:s') . '</p>';
        $html .= '</body></html>';

        return response($html, 200)->header('Content-Type', 'text/html; charset=UTF-8');
    }

    /** اسم الوردية: إسناد الموظف أولاً، ثم أقرب وردية لوقت البصمة. */
    private function resolveShiftName(Employee $employee, Carbon $anchor, string $boundary, string $tz): string
    {
        $date = $anchor->copy()->setTimezone($tz)->toDateString();
        $shiftId = $employee->getEffectiveShiftForDate($date) ?: $employee->work_shift_id;
        $assigned = $shiftId ? WorkShift::find($shiftId) : null;
        $nearest = $this->nearestShiftForBoundary($anchor, $boundary, $tz);

        if ($assigned) {
            $assignedDistance = $this->boundaryDistanceMinutes($anchor, $assigned, $boundary, $tz);
            $nearestDistance = $nearest ? $this->boundaryDistanceMinutes($anchor, $nearest, $boundary, $tz) : PHP_INT_MAX;
            if (!$nearest || $assignedDistance <= $nearestDistance) {
                return $assigned->name ?: 'بدون اسم';
            }
        }

        return $nearest?->name ?: ($assigned?->name ?: 'بدون وردية');
    }

    private function nearestShiftForBoundary(Carbon $punch, string $field, string $tz): ?WorkShift
    {
        $shifts = WorkShift::where('active', true)->get();
        if ($shifts->isEmpty()) {
            $shifts = WorkShift::all();
        }

        $best = null;
        $bestDistance = PHP_INT_MAX;
        foreach ($shifts as $shift) {
            $distance = $this->boundaryDistanceMinutes($punch, $shift, $field, $tz);
            if ($distance < $bestDistance) {
                $best = $shift;
                $bestDistance = $distance;
            }
        }

        return $best;
    }

    /** الفرق بالدقائق بين البصمة وأقرب حدّ للوردية (أمس/اليوم/غداً). */
    private function boundaryDistanceMinutes(Carbon $punch, WorkShift $shift, string $field, string $tz): int
    {
        if (!$shift->{$field}) {
            return PHP_INT_MAX;
        }
        $local = $punch->copy()->setTimezone($tz);
        $punchMinutes = ((int) $local->format('H')) * 60 + (int) $local->format('i');
        [$hours, $minutes] = explode(':', substr($shift->{$field}, 0, 5));
        $shiftMinutes = ((int) $hours) * 60 + (int) $minutes;

        $best = PHP_INT_MAX;
        foreach ([-1, 0, 1] as $offset) {
            $best = min($best, abs($offset * 1440 + $shiftMinutes - $punchMinutes));
        }

        return $best;
    }

    /**
     * نافذة طباعة بأسماء المدوامين حالياً.
     * الموظف يُعد مدواماً إذا كانت آخر بصمة سجّلها هي «حضور» (أي توجد جلسة
     * مفتوحة لم يُغلقها انصراف لاحق)، بغض النظر عن عمر البصمة أو يومها.
     * يُعرض صف واحد فقط لكل موظف (أحدث جلسة مفتوحة) لتجنب التكرار.
     */
    public function exportPresentNowPdf(Request $request)
    {
        $tz = 'Africa/Khartoum';
        $now = Carbon::now($tz);

        // آخر بصمة دخول وآخر بصمة انصراف لكل موظف عبر كل سجلاته (كل الأيام)
        $lastPunches = DB::table('attendance_records')
            ->select(
                'employee_id',
                DB::raw('MAX(check_in_time) AS last_in'),
                DB::raw('MAX(check_out_time) AS last_out')
            )
            ->groupBy('employee_id')
            ->get();

        // من كانت بصمته الأخيرة حضوراً فقط (جلسة مفتوحة حالياً)
        $presentEmployeeIds = $lastPunches
            ->filter(function ($row) {
                if (!$row->last_in) {
                    return false;
                }
                return !$row->last_out || strtotime($row->last_in) > strtotime($row->last_out);
            })
            ->pluck('employee_id')
            ->all();

        $records = AttendanceRecord::with(['employee' => function ($q) {
                $q->withTrashed();
            }, 'employee.department'])
            ->whereIn('employee_id', $presentEmployeeIds)
            ->whereNotNull('check_in_time')
            ->whereNull('check_out_time')
            ->where(function ($q) {
                $q->where('is_absent', false)->orWhereNull('is_absent');
            })
            ->orderBy('check_in_time', 'desc')
            ->get()
            // جلسة واحدة فقط لكل موظف: أحدث جلسة مفتوحة
            ->unique('employee_id')
            ->sortBy('check_in_time')
            ->values();

        $orgSetting = \App\Models\Setting::where('key', 'organization')->first();
        $orgData = [];
        if ($orgSetting) {
            if (is_array($orgSetting->value)) {
                $orgData = $orgSetting->value;
            } elseif (is_string($orgSetting->value)) {
                $orgData = json_decode($orgSetting->value, true) ?? [];
            }
        }
        $orgName = $orgData['name'] ?? 'مؤسسة ITQAN HR';

        $html = '<html dir="rtl"><head><meta charset="UTF-8"><style>
            body { font-family: Arial, sans-serif; direction: rtl; }
            h1 { text-align: center; color: #333; margin-bottom: 5px; }
            h2 { text-align: center; color: #2b6cb0; margin-top: 0; }
            .header-info { text-align: center; margin-bottom: 12px; color: #444; }
            .count-box { text-align: center; margin: 12px auto 18px; padding: 10px; width: 60%; background: #f0fff4; border: 1px solid #9ae6b4; border-radius: 6px; font-size: 16px; }
            .count-box strong { color: #276749; font-size: 20px; }
            table { width: 100%; border-collapse: collapse; margin-top: 10px; }
            th { background: #2f855a; color: white; padding: 10px; border: 1px solid #ddd; }
            td { padding: 8px; border: 1px solid #ddd; text-align: center; }
            tr:nth-child(even) { background: #f9f9f9; }
            .empty { text-align: center; padding: 30px; color: #777; }
            @media print { @page { size: landscape; } }
        </style></head><body>';

        $html .= '<h1>' . e($orgName) . '</h1>';
        $html .= '<h2>كشف المدوامين الحاليين</h2>';
        $html .= '<div class="header-info">وقت الكشف: ' . $now->format('Y-m-d h:i A') . '</div>';
        $html .= '<div class="count-box">عدد المدوامين الآن: <strong>' . $records->count() . '</strong> موظف</div>';

        if ($records->isEmpty()) {
            $html .= '<div class="empty">لا يوجد موظفون مدوامون حالياً</div>';
        } else {
            $html .= '<table><thead><tr>';
            $html .= '<th>#</th><th>اسم الموظف</th><th>القسم</th><th>المسمى الوظيفي</th>';
            $html .= '<th>رقم البصمة</th><th>وقت الدخول</th><th>المدة حتى الآن</th>';
            $html .= '</tr></thead><tbody>';

            foreach ($records as $index => $record) {
                $employee = $record->employee;
                $checkIn = $record->check_in_time instanceof Carbon
                    ? $record->check_in_time->copy()->setTimezone($tz)
                    : Carbon::parse($record->check_in_time)->setTimezone($tz);
                $minutes = max(0, (int) $checkIn->diffInMinutes($now));
                $hours = intdiv($minutes, 60);
                $mins = $minutes % 60;
                $duration = ($hours > 0 ? $hours . ' ساعة' : '') . ($mins > 0 ? ($hours > 0 ? ' و' : '') . $mins . ' دقيقة' : '');
                if ($duration === '') {
                    $duration = 'أقل من دقيقة';
                }

                $html .= '<tr>';
                $html .= '<td>' . ($index + 1) . '</td>';
                $html .= '<td>' . e($employee->name ?? '-') . '</td>';
                $html .= '<td>' . e($employee->department->name ?? '-') . '</td>';
                $html .= '<td>' . e($employee->position ?? '-') . '</td>';
                $html .= '<td>' . e($employee->device_user_id ?? '-') . '</td>';
                $html .= '<td>' . $checkIn->format('Y-m-d h:i A') . '</td>';
                $html .= '<td>' . $duration . '</td>';
                $html .= '</tr>';
            }

            $html .= '</tbody></table>';
        }

        $html .= '<p style="text-align:center; margin-top:30px; color:#666;">Generated: ' . $now->format('Y-m-d H:i:s') . '</p>';
        $html .= '</body></html>';

        return response($html, 200)
            ->header('Content-Type', 'text/html; charset=UTF-8');
    }

    private function getTypeLabel($type)
    {
        $labels = [
            'on_time' => 'في الوقت',
            'late' => 'متأخر',
            'early' => 'مبكر',
        ];
        return $labels[$type] ?? '-';
    }
}
