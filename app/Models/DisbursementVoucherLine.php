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

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['account_id', 'description', 'amount'];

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
