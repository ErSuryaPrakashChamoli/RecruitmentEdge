<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const array TABLES = ['recruitment_stages', 'requisition_pipeline_stages'];

    /**
     * The stage "Shortlisted" is called "Profile Shortlisted" (owner, 2026-12-19). Its code stays `shortlisted`. The
     * stages already copied onto requisitions get the name too, or open positions would keep showing the old one; a
     * stage a client named differently keeps its own name.
     */
    public function up(): void
    {
        $this->rename('Shortlisted', 'Profile Shortlisted');
    }

    public function down(): void
    {
        $this->rename('Profile Shortlisted', 'Shortlisted');
    }

    private function rename(string $from, string $to): void
    {
        foreach (self::TABLES as $table) {
            DB::table($table)->where('code', 'shortlisted')->where('name', $from)->update(['name' => $to]);
        }
    }
};
