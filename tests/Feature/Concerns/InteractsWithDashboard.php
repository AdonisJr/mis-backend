<?php

namespace Tests\Feature\Concerns;

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

trait InteractsWithDashboard
{
    private const DASHBOARD_URL = '/api/mis/dashboard';

    private const DASHBOARD_ATTENDANCE_KEYS = ['date', 'scope', 'summary', 'scans_per_hour', 'latest_scans'];

    private const DASHBOARD_SUMMARY_KEYS = ['enrolled', 'present', 'late', 'not_yet_scanned'];

    private const DASHBOARD_SCAN_KEYS = ['id', 'scanned_at', 'direction', 'student', 'grade_level', 'section'];

    private const DASHBOARD_ENROLLMENT_KEYS = ['school_year', 'enrolled_count', 'by_grade_level', 'recent_enrollment_count', 'students_on_hold'];

    private const DASHBOARD_SERIES_KEYS = ['grade_level', 'program', 'enrolled_count'];

    private const DASHBOARD_SCHOOL_COLLECTIONS_KEYS = ['scope', 'date', 'today', 'month', 'daily', 'outstanding_ar', 'government_claims_outstanding'];

    private const DASHBOARD_OWN_COLLECTIONS_KEYS = ['scope', 'date', 'today', 'open_total'];

    private const DASHBOARD_ACCOUNTING_KEYS = ['as_of', 'cash_on_hand', 'cash_in_bank', 'vouchers_awaiting_approval', 'vouchers_awaiting_release', 'unposted_event_count', 'undeposited_closeouts', 'draft_journal_entry_count'];

    private const DASHBOARD_CASH_KEYS = ['is_mapped', 'account', 'balance'];

    private const DASHBOARD_VOUCHER_KEYS = ['count', 'gross_total', 'net_total'];

    private function fetchDashboard(string $token, string $group): TestResponse
    {
        // a different token needs a fresh guard, which otherwise keeps the user of the previous request
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->getJson(self::DASHBOARD_URL.'/'.$group);
    }

    private function createDashboardRoleToken(string ...$roleNames): string
    {
        $user = User::factory()->create(['email' => implode('-', $roleNames).'@dashboard.test']);

        foreach ($roleNames as $roleName) {
            $user->roles()->attach(Role::firstOrCreate(['name' => $roleName]));
        }

        return $user->createToken('dashboard-test')->plainTextToken;
    }

    private function countDashboardQueries(): int
    {
        // Sanctum writes the token's last_used_at only on the first request, so token queries are left out of the comparison
        return collect(DB::getQueryLog())->reject(fn (array $loggedQuery) => str_contains($loggedQuery['query'], 'personal_access_tokens'))->count();
    }
}
