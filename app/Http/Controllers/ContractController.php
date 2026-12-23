<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Setting;
use Illuminate\Http\Request;

class ContractController extends Controller
{
    use PdfHelpersTrait;

    public function generate(Request $request, $employeeId)
    {
        $employee = Employee::with('department')->findOrFail($employeeId);

        $orgSetting = Setting::where('key', 'organization')->first();
        $org = $orgSetting ? $orgSetting->value : [];

        $orgName = $org['name'] ?? '_________';
        $orgAddress = $org['address'] ?? '_________';
        $orgPhone = $org['phone'] ?? '_________';
        $managerName = $org['manager_name'] ?? '_________';
        $orgLogo = isset($org['logo']) ? public_path('storage/' . $org['logo']) : null;
        $orgStamp = isset($org['stamp']) ? public_path('storage/' . $org['stamp']) : null;

        $logoBase64 = null;
        $stampBase64 = null;
        
        if ($orgLogo && file_exists($orgLogo)) {
            $logoBase64 = 'data:image/' . pathinfo($orgLogo, PATHINFO_EXTENSION) . ';base64,' . base64_encode(file_get_contents($orgLogo));
        }
        if ($orgStamp && file_exists($orgStamp)) {
            $stampBase64 = 'data:image/' . pathinfo($orgStamp, PATHINFO_EXTENSION) . ';base64,' . base64_encode(file_get_contents($orgStamp));
        }

        $durationMonths = (int) $request->input('duration_months', 12);
        $startDate = $request->input('start_date') ?: ($employee->contract_end_date?->copy()->addDay()->format('Y-m-d') ?? now()->format('Y-m-d'));
        $endDate = \Carbon\Carbon::parse($startDate)->addMonthsNoOverflow($durationMonths)->subDay()->format('Y-m-d');
        $baseSalary = floatval($employee->base_salary) ?: 0;
        $positionAllowance = floatval($employee->position_allowance) ?: 0;
        $totalSalary = $baseSalary + $positionAllowance;

        $data = [
            'orgName' => $orgName,
            'orgAddress' => $orgAddress,
            'orgPhone' => $orgPhone,
            'managerName' => $managerName,
            'employee' => $employee,
            'baseSalary' => $baseSalary,
            'positionAllowance' => $positionAllowance,
            'totalSalary' => $totalSalary,
            'durationMonths' => $durationMonths,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'date' => now()->format('Y-m-d'),
            'logoBase64' => $logoBase64,
            'stampBase64' => $stampBase64,
        ];

        $html = view('contracts.employment', $data)->render();

        ob_start();
        $pdf = $this->createTcpdf();
        ob_end_clean();

        $pdf->SetCreator('SCARLET HR');
        $pdf->SetAuthor($orgName);
        $pdf->SetTitle('عقد عمل');
        $pdf->SetSubject('عقد عمل');

        $pdf->setRTL(true);
        $pdf->SetFont($this->getConfiguredFont(), '', 10);
        $pdf->SetAutoPageBreak(true, 25);

        $pdf->AddPage();

        ob_start();
        $pdf->writeHTML(\App\Services\ArabicPdfService::fixAllah($this->applyPdfTheme($html)), true, false, true, false, 'R');
        ob_end_clean();

        $pdfContent = $pdf->Output('contract.pdf', 'S');

        $filename = "contract_{$employee->name}_{$data['date']}.pdf";
        $dir = storage_path('app/public/contracts');
        if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
        $stored = 'contracts/' . time() . '_' . preg_replace('/[^A-Za-z0-9_-.]/', '_', $filename);
        file_put_contents(storage_path('app/public/' . $stored), $pdfContent);
        $employee->contract_start_date = $startDate;
        $employee->contract_end_date = $endDate;
        $employee->contract_duration_months = $durationMonths;
        $employee->contract_attachment = $stored;
        $employee->save();

        return response($pdfContent, 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'attachment; filename*=UTF-8\'\'' . rawurlencode($filename))
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Access-Control-Allow-Methods', 'GET, OPTIONS')
            ->header('Access-Control-Allow-Headers', '*');
    }
}
