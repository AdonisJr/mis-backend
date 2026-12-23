<?php

namespace App\Models;

use Database\Factories\PayrollPaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollPayment extends Model
{
    /** @use HasFactory<PayrollPaymentFactory> */
    use HasFactory;

    public const SCOPE_RUN = 'run';

    public const SCOPE_LINES = 'lines';

    public const SCOPES = [self::SCOPE_RUN, self::SCOPE_LINES];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['payment_date', 'bank_account_id', 'bank_reference'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payment_date' => 'date:Y-m-d',
            'bank_account_id' => 'integer',
            'line_count' => 'integer',
            'amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<PayrollRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'bank_account_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** @return HasMany<PayrollRunLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PayrollRunLine::class, 'payroll_payment_id');
    }
}
