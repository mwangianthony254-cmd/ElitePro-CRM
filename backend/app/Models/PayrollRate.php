<?php

namespace App\Models;

/** The tax and contribution figures from one month onwards. Changing any of them removes the confirmation. */
class PayrollRate extends BaseModel
{
    public const NUMBERS = ['personal_relief', 'insurance_relief_rate', 'insurance_relief_cap', 'pension_cap', 'mortgage_cap', 'nssf_rate', 'nssf_lower', 'nssf_upper', 'shif_rate', 'shif_minimum', 'housing_rate', 'nita_levy'];

    protected $attributes = ['housing_on_extras' => true, 'remit_day' => 9];

    protected function casts(): array
    {
        return array_fill_keys(self::NUMBERS, 'float') + ['bands' => 'array', 'housing_on_extras' => 'boolean', 'confirmed_at' => 'datetime'];
    }

    public static function for(string $month): ?self
    {
        return self::where('starts_month', '<=', $month)->orderByDesc('starts_month')->first();
    }

    public function confirmer()
    {
        return $this->belongsTo(User::class, 'confirmed_by')->withTrashed()->select('id', 'name');
    }
}
