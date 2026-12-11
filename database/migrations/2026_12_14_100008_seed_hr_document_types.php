<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // literal names: this migration must insert and compare the same rows even if the catalog changes later
    private const SEED_NAMES = [
        'Resume',
        'PSA Birth Certificate',
        'NBI Clearance',
        'TIN ID',
        'SSS E-1',
        'PhilHealth MDR',
        'Pag-IBIG MDF',
        'Diploma / TOR',
        'PRC License',
        'Medical Certificate',
        'Contract',
        'Memo',
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $takenNames = DB::table('hr_document_types')->pluck('name')->map(fn (string $name) => mb_strtolower($name))->all();
        $missingNames = array_filter(self::SEED_NAMES, fn (string $seedName) => ! in_array(mb_strtolower($seedName), $takenNames, true));

        if ($missingNames === []) {
            return;
        }

        $insertedAt = now();

        DB::table('hr_document_types')->insert(array_map(fn (string $seedName) => [
            'name' => $seedName,
            'is_active' => true,
            'created_at' => $insertedAt,
            'updated_at' => $insertedAt,
        ], array_values($missingNames)));
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // a rollback drops employee_documents before this migration, so the table may already be gone
        $usedTypeIds = Schema::hasTable('employee_documents') ? DB::table('employee_documents')->pluck('hr_document_type_id')->all() : [];

        DB::table('hr_document_types')
            ->whereIn(DB::raw('LOWER(name)'), array_map(fn (string $seedName) => mb_strtolower($seedName), self::SEED_NAMES))
            ->whereNotIn('id', $usedTypeIds)
            ->delete();
    }
};
