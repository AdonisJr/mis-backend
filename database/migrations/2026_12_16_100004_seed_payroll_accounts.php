<?php

use App\Models\Account;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const SEEDED_COLUMNS = ['code', 'name', 'type', 'subtype', 'is_contra', 'description', 'is_active'];

    // literal copies, not the Account catalog constants: this migration must insert and compare the same rows even if the Account catalog changes later
    private const SEED_ROWS = [
        ['code' => '1120', 'name' => 'Advances to Employees', 'type' => 'asset', 'subtype' => 'current_asset', 'is_contra' => false],
        ['code' => '2120', 'name' => 'Loans Payable', 'type' => 'liability', 'subtype' => 'current_liability', 'is_contra' => false],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->insertMissingRows();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (self::SEED_ROWS as $seedRow) {
            $this->deleteUntouchedSeedRow($seedRow);
        }
    }

    private function insertMissingRows(): void
    {
        $takenCodes = DB::table('accounts')->pluck('code')->all();
        $takenNames = DB::table('accounts')->pluck('name')->map(fn (string $name) => mb_strtolower($name))->all();
        $missingRows = array_filter(self::SEED_ROWS, fn (array $seedRow) => ! in_array($seedRow['code'], $takenCodes, true) && ! in_array(mb_strtolower($seedRow['name']), $takenNames, true));

        if ($missingRows === []) {
            return;
        }

        $insertedAt = now();

        DB::table('accounts')->insert(array_map(fn (array $seedRow) => [...$seedRow, 'description' => null, 'is_active' => true, 'created_at' => $insertedAt, 'updated_at' => $insertedAt], array_values($missingRows)));
    }

    private function deleteUntouchedSeedRow(array $seedRow): void
    {
        $account = Account::where('code', $seedRow['code'])->first();

        if (! $account || $account->isUsed() || ! $this->isSeedRowUntouched($account, $seedRow)) {
            return;
        }

        $account->delete();
    }

    private function isSeedRowUntouched(Account $account, array $seedRow): bool
    {
        // compared in PHP on cast values: a case-insensitive collation would hide a case-only rename in SQL
        return $account->only(self::SEEDED_COLUMNS) === [...$seedRow, 'description' => null, 'is_active' => true];
    }
};
