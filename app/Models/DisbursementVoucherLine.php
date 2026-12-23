<?php

namespace App\Models;

use Database\Factories\DisbursementVoucherLineFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DisbursementVoucherLine extends Model
{
    /** @use HasFactory<DisbursementVoucherLineFactory> */
    use HasFactory;

    public const AGENCY_SSS = 'sss';

    public const AGENCY_PHILHEALTH = 'philhealth';

    public const AGENCY_PAGIBIG = 'pagibig';

    public const AGENCY_BIR = 'bir';

    public const AGENCY_LOANS = 'loans';

    public const REMITTANCE_AGENCIES = [self::AGENCY_SSS, self::AGENCY_PHILHEALTH, self::AGENCY_PAGIBIG, self::AGENCY_BIR, self::AGENCY_LOANS];

    public const REMITTANCE_AGENCY_LABELS = [
        self::AGENCY_SSS => 'SSS',
        self::AGENCY_PHILHEALTH => 'PhilHealth',
        self::AGENCY_PAGIBIG => 'Pag-IBIG',
        self::AGENCY_BIR => 'BIR withholding tax',
        self::AGENCY_LOANS => 'SSS and Pag-IBIG loans',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['account_id', 'description', 'amount', 'remittance_agency', 'remittance_month'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'disbursement_voucher_id' => 'integer',
            'account_id' => 'integer',
        ];
    }

    /** @return BelongsTo<DisbursementVoucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(DisbursementVoucher::class, 'disbursement_voucher_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
