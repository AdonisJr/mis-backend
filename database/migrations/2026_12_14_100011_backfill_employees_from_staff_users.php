<?php

use App\Support\EmployeeNumberAllocator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // literals, not Role constants: this migration must pick the same users even if the constants change later
    private const MOBILE_ROLE_NAMES = ['student', 'parent'];

    private const TRANSACTION_ATTEMPTS = 3;

    private const NAME_PART_MAX_LENGTH = 100;

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::transaction(fn () => $this->insertMissingEmployees(), self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::transaction(fn () => $this->deleteUntouchedEmployees(), self::TRANSACTION_ATTEMPTS);
    }

    private function insertMissingEmployees(): void
    {
        foreach ($this->listUnlinkedStaffUsers() as $staffUser) {
            $this->insertEmployeeFor($staffUser);
        }
    }

    /**
     * @return list<object>
     */
    private function listUnlinkedStaffUsers(): array
    {
        $mobileUserIds = DB::table('role_user')
            ->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->whereIn('roles.name', self::MOBILE_ROLE_NAMES)
            ->select('role_user.user_id');

        return DB::table('users')
            ->whereNotIn('users.id', $mobileUserIds)
            ->whereNotIn('users.id', DB::table('employees')->whereNotNull('user_id')->select('user_id'))
            ->orderBy('users.id')
            ->get(['users.id', 'users.name', 'users.contact'])
            ->all();
    }

    private function insertEmployeeFor(object $staffUser): void
    {
        $nameParts = $this->splitName((string) $staffUser->name);
        $insertedAt = now();

        DB::table('employees')->insert([
            'employee_no' => EmployeeNumberAllocator::allocateNext(),
            'last_name' => $nameParts['last_name'],
            'first_name' => $nameParts['first_name'],
            'contact' => $staffUser->contact,
            'user_id' => $staffUser->id,
            'employment_status' => 'active',
            'created_at' => $insertedAt,
            'updated_at' => $insertedAt,
        ]);
    }

    /**
     * @return array{last_name: string, first_name: string}
     */
    private function splitName(string $fullName): array
    {
        $trimmedName = trim($fullName);

        if (str_contains($trimmedName, ',')) {
            [$lastName, $firstName] = explode(',', $trimmedName, 2);
        } else {
            [$lastName, $firstName] = $this->splitByWords($trimmedName);
        }

        // the columns are string(100) while users.name allows 255, so one long name must not abort the single transaction
        return [
            'last_name' => mb_substr(trim($lastName), 0, self::NAME_PART_MAX_LENGTH),
            'first_name' => mb_substr(trim($firstName), 0, self::NAME_PART_MAX_LENGTH),
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitByWords(string $trimmedName): array
    {
        $words = preg_split('/\s+/', $trimmedName, -1, PREG_SPLIT_NO_EMPTY);

        if ($words === []) {
            return ['', ''];
        }

        $lastName = array_pop($words);

        return [$lastName, implode(' ', $words)];
    }

    private function deleteUntouchedEmployees(): void
    {
        DB::table('employees')
            ->whereNotNull('user_id')
            ->whereColumn('created_at', 'updated_at')
            ->whereNotIn('id', DB::table('employee_audit_logs')->whereNotNull('employee_id')->select('employee_id'))
            ->whereNotIn('id', DB::table('employee_rate_changes')->select('employee_id'))
            ->whereNotIn('id', DB::table('employee_documents')->select('employee_id'))
            ->whereNotIn('id', DB::table('employment_contracts')->select('employee_id'))
            ->delete();

        if (! DB::table('employees')->exists()) {
            DB::table('receipt_counters')->where('series', EmployeeNumberAllocator::SERIES)->delete();
        }
    }
};
