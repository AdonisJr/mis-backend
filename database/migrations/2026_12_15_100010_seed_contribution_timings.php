<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // literal values: this migration must insert and compare the same rows even if the model constants change later
    private const CONTRIBUTIONS = ['sss', 'philhealth', 'pagibig'];

    private const DEFAULT_TIMING = 'second';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $takenContributions = DB::table('contribution_timings')->pluck('contribution')->all();
        $missingContributions = array_values(array_diff(self::CONTRIBUTIONS, $takenContributions));
        $seededAt = now();

        DB::table('contribution_timings')->insert(array_map(fn (string $contribution) => [
            'contribution' => $contribution,
            'timing' => self::DEFAULT_TIMING,
            'created_at' => $seededAt,
            'updated_at' => $seededAt,
        ], $missingContributions));
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('contribution_timings')->whereIn('contribution', self::CONTRIBUTIONS)->delete();
    }
};
