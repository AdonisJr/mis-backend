<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\ApplicantFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Applicant extends Model
{
    /** @use HasFactory<ApplicantFactory> */
    use HasFactory;

    public const SOURCES = ['walk_in', 'referral', 'online_post'];

    public const MATCH_EMAIL = 'email';

    public const MATCH_NAME_BIRTH_DATE = 'name_birth_date';

    public const PURGED_MESSAGE = 'The applicant was purged and cannot change.';

    public const HAS_APPLICATIONS_MESSAGE = 'The applicant has applications and cannot be deleted.';

    public const PERSONAL_FIELDS = ['last_name', 'first_name', 'middle_name', 'birth_date', 'contact', 'email', 'address', 'file_path', 'file_name', 'file_mime', 'file_size'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'last_name',
        'first_name',
        'middle_name',
        'birth_date',
        'contact',
        'email',
        'address',
        'source',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birth_date' => 'date:Y-m-d',
            'file_size' => 'integer',
            'purged_at' => 'datetime',
        ];
    }

    /** @return HasMany<Application, $this> */
    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    public function isPurged(): bool
    {
        return $this->purged_at !== null;
    }

    // purgeable: not purged, at least one application, all of them rejected or withdrawn, and no stage event after the cutoff date (the cutoff date itself is still purged)
    /** @param Builder<Applicant> $query */
    public function scopePurgeableBy(Builder $query, CarbonInterface $cutoffDate): void
    {
        $query->whereNull('purged_at')
            ->whereHas('applications')
            ->whereDoesntHave('applications', fn (Builder $applicationQuery) => $applicationQuery->whereNotIn('stage', Application::PURGEABLE_STAGES))
            ->whereDoesntHave('applications.stageEvents', fn (Builder $eventQuery) => $eventQuery->whereDate('created_at', '>', $cutoffDate->toDateString()));
    }

    /** @return list<array{id: int, last_name: string, first_name: string, email: string|null, birth_date: string|null, matched_on: list<string>}> other applicants this one may duplicate */
    public function listDuplicateWarnings(): array
    {
        $matchedOn = [];

        foreach ($this->findEmailMatchIds() as $matchId) {
            $matchedOn[$matchId][] = self::MATCH_EMAIL;
        }

        foreach ($this->findNameMatchIds() as $matchId) {
            $matchedOn[$matchId][] = self::MATCH_NAME_BIRTH_DATE;
        }

        ksort($matchedOn);
        $matchedApplicants = self::whereKey(array_keys($matchedOn))->orderBy('id')->get();

        return $matchedApplicants->map(fn (self $matchedApplicant) => [
            'id' => $matchedApplicant->id,
            'last_name' => $matchedApplicant->last_name,
            'first_name' => $matchedApplicant->first_name,
            'email' => $matchedApplicant->email,
            'birth_date' => $matchedApplicant->birth_date?->toDateString(),
            'matched_on' => $matchedOn[$matchedApplicant->id],
        ])->all();
    }

    // clears every personal field and the resume columns in place; the rows that count applicants by opening, stage and source stay
    public function anonymize(): ?string
    {
        $stalePath = $this->file_path;
        $this->forceFill([...array_fill_keys(self::PERSONAL_FIELDS, null), 'purged_at' => now()])->save();

        return $stalePath;
    }

    /** @return list<int> */
    private function findEmailMatchIds(): array
    {
        if ($this->email === null) {
            return [];
        }

        return $this->buildOtherApplicantQuery()->whereRaw('LOWER(email) = LOWER(?)', [$this->email])->pluck('id')->all();
    }

    /** @return list<int> */
    private function findNameMatchIds(): array
    {
        if ($this->birth_date === null || $this->last_name === null || $this->first_name === null) {
            return [];
        }

        return $this->buildOtherApplicantQuery()
            ->whereRaw('LOWER(TRIM(last_name)) = LOWER(TRIM(?))', [$this->last_name])
            ->whereRaw('LOWER(TRIM(first_name)) = LOWER(TRIM(?))', [$this->first_name])
            ->whereDate('birth_date', $this->birth_date->toDateString())
            ->pluck('id')
            ->all();
    }

    /** @return Builder<Applicant> */
    private function buildOtherApplicantQuery(): Builder
    {
        return self::whereNull('purged_at')->where('id', '!=', $this->id);
    }
}
