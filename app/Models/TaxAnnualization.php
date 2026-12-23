<?php

namespace App\Models;

use Database\Factories\TaxAnnualizationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaxAnnualization extends Model
{
    /** @use HasFactory<TaxAnnualizationFactory> */
    use HasFactory;

    public const FIGURE_ATTRIBUTES = [
        'present_taxable_compensation', 'present_tax_withheld', 'previous_taxable_compensation', 'previous_tax_withheld',
        'annual_taxable_compensation', 'annual_tax_due', 'total_tax_withheld', 'additional_tax', 'tax_refund',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'year',
        'present_taxable_compensation', 'present_tax_withheld', 'previous_taxable_compensation', 'previous_tax_withheld',
        'annual_taxable_compensation', 'annual_tax_due', 'total_tax_withheld', 'additional_tax', 'tax_refund',
        'payroll_run_id', 'payroll_run_line_id', 'withholding_version_id',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'present_taxable_compensation' => 'decimal:2',
            'present_tax_withheld' => 'decimal:2',
            'previous_taxable_compensation' => 'decimal:2',
            'previous_tax_withheld' => 'decimal:2',
            'annual_taxable_compensation' => 'decimal:2',
            'annual_tax_due' => 'decimal:2',
            'total_tax_withheld' => 'decimal:2',
            'additional_tax' => 'decimal:2',
            'tax_refund' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<PayrollRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    /** @return BelongsTo<PayrollRunLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(PayrollRunLine::class, 'payroll_run_line_id');
    }
}
