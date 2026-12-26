<?php

namespace App\Models;

/** One person's pay for one month, kept exactly as it was worked out. */
class Payslip extends BaseModel
{
    public const AMOUNTS = ['gross', 'commission', 'expenses_repaid', 'nssf', 'nssf_employer', 'shif', 'housing', 'housing_employer', 'nita', 'pension', 'mortgage', 'taxable', 'tax', 'relief', 'insurance_relief', 'paye', 'advance', 'third_party', 'net'];

    protected static ?string $codePrefix = 'PS';

    protected $hidden = ['payee'];

    protected array $auditHidden = ['payee', 'lines', ...self::AMOUNTS];

    protected function casts(): array
    {
        return array_fill_keys(self::AMOUNTS, 'float') + ['lines' => 'array', 'payee' => 'encrypted:array'];
    }

    public function run()
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
