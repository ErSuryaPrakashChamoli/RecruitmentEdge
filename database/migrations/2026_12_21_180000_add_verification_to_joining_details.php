<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Joining details are verified by the recruiter before a hand-over (expand only):
     *
     * - candidate_onboarding_details: when the candidate was last reminded, what they were asked to correct, and who
     *   verified the details when;
     * - candidate_documents: why a document was refused, in words the candidate reads. `remarks` stays for staff.
     */
    public function up(): void
    {
        Schema::table('candidate_onboarding_details', function (Blueprint $table): void {
            $table->timestamp('reminded_at')->nullable()->after('requested_by');
            $table->string('correction_note', 500)->nullable()->after('submitted_at');
            $table->timestamp('details_verified_at')->nullable()->after('correction_note');
            $table->unsignedBigInteger('details_verified_by')->nullable()->after('details_verified_at');
            $table->foreign('details_verified_by', 'cand_onboarding_verified_by_fk')->references('id')->on('employees')->nullOnDelete();
        });

        Schema::table('candidate_documents', function (Blueprint $table): void {
            $table->string('rejection_reason', 500)->nullable()->after('remarks');
        });
    }

    public function down(): void
    {
        Schema::table('candidate_documents', function (Blueprint $table): void {
            $table->dropColumn('rejection_reason');
        });

        Schema::table('candidate_onboarding_details', function (Blueprint $table): void {
            $table->dropForeign('cand_onboarding_verified_by_fk');
            $table->dropColumn(['reminded_at', 'correction_note', 'details_verified_at', 'details_verified_by']);
        });
    }
};
