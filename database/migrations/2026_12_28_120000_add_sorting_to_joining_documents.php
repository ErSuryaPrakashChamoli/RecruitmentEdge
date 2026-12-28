<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Joining documents that are easy to review (expand only):
     *
     * - candidate_documents: the name the file had on the sender's device, and when a file that held several documents was
     *   sorted into them (it is kept as the original);
     * - candidate_onboarding_details: when nothing was missing any more, whether or not the candidate pressed Submit.
     */
    public function up(): void
    {
        Schema::table('candidate_documents', function (Blueprint $table): void {
            $table->string('original_name')->nullable()->after('file_path');
            $table->timestamp('sorted_at')->nullable()->after('rejection_reason');
        });

        Schema::table('candidate_onboarding_details', function (Blueprint $table): void {
            $table->timestamp('all_in_at')->nullable()->after('submitted_at');
        });
    }

    public function down(): void
    {
        Schema::table('candidate_onboarding_details', function (Blueprint $table): void {
            $table->dropColumn('all_in_at');
        });

        Schema::table('candidate_documents', function (Blueprint $table): void {
            $table->dropColumn(['original_name', 'sorted_at']);
        });
    }
};
