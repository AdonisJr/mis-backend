<?php

namespace App\Models;

use Database\Factories\YearEndCloseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class YearEndClose extends Model
{
    /** @use HasFactory<YearEndCloseFactory> */
    use HasFactory;

    public const STATUS_PREPARED = 'prepared';

    public const STATUS_POSTED = 'posted';

    public const STATUS_UNDONE = 'undone';

    public const STATUSES = [self::STATUS_PREPARED, self::STATUS_POSTED, self::STATUS_UNDONE];

    public const TRANSACTION_ATTEMPTS = 3;

    public const CLOSING_DATE_FORMAT = '%04d-12-31';

    public const ENTRY_DESCRIPTION_FORMAT = 'Year-end close %d';

    public const DETAIL_RELATIONS = ['preparer', 'poster', 'undoer', 'journalEntry', 'reversalEntry'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['year'];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['status' => self::STATUS_PREPARED];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'prepared_by' => 'integer',
            'posted_by' => 'integer',
            'undone_by' => 'integer',
            'journal_entry_id' => 'integer',
            'reversal_entry_id' => 'integer',
            'prepared_at' => 'datetime',
            'posted_at' => 'datetime',
            'undone_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    /** @return BelongsTo<User, $this> */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    /** @return BelongsTo<User, $this> */
    public function undoer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'undone_by');
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function reversalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_entry_id');
    }

    public function isPrepared(): bool
    {
        return $this->status === self::STATUS_PREPARED;
    }

    public function isPosted(): bool
    {
        return $this->status === self::STATUS_POSTED;
    }

    public function isUndone(): bool
    {
        return $this->status === self::STATUS_UNDONE;
    }

    public function getClosingDate(): string
    {
        return sprintf(self::CLOSING_DATE_FORMAT, $this->year);
    }

    /** The year's current close: its row with the highest id. */
    public static function findCurrent(int $year): ?self
    {
        return self::where('year', $year)->orderByDesc('id')->first();
    }

    public static function lockCurrent(int $year): ?self
    {
        return self::where('year', $year)->orderByDesc('id')->lockForUpdate()->first();
    }

    public static function findLatestPostedYear(): ?int
    {
        $latestYear = self::where('status', self::STATUS_POSTED)->max('year');

        return $latestYear === null ? null : (int) $latestYear;
    }
}
