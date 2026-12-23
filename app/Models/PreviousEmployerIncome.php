<?php

namespace App\Models;

use Database\Factories\PreviousEmployerIncomeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PreviousEmployerIncome extends Model
{
    /** @use HasFactory<PreviousEmployerIncomeFactory> */
    use HasFactory;

    public const AMOUNT_ATTRIBUTES = ['taxable_compensation', 'non_taxable_compensation', 'tax_withheld'];

    public const TRANSACTION_ATTEMPTS = 3;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['year', 'employer_name', 'employer_tin', 'taxable_compensation', 'non_taxable_compensation', 'tax_withheld'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'taxable_compensation' => 'decimal:2',
            'non_taxable_compensation' => 'decimal:2',
            'tax_withheld' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
