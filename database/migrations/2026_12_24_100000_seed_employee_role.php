<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // literal, not Role::EMPLOYEE: this migration must insert the same row even if the constant changes later
    private const ROLE_NAME = 'employee';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::table('roles')->where('name', self::ROLE_NAME)->exists()) {
            return;
        }

        $insertedAt = now();
        DB::table('roles')->insert(['name' => self::ROLE_NAME, 'created_at' => $insertedAt, 'updated_at' => $insertedAt]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $roleId = DB::table('roles')->where('name', self::ROLE_NAME)->value('id');

        if ($roleId === null || DB::table('role_user')->where('role_id', $roleId)->exists()) {
            return;
        }

        DB::table('roles')->where('id', $roleId)->delete();
    }
};
