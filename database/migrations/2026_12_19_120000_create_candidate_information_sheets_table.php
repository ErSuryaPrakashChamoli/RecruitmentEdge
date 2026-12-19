<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The information sheet a candidate fills in on their phone (expand only):
     *
     * - employees.form_code: the code in a recruiter's own form link, so a filled sheet reaches that recruiter;
     * - candidate_information_sheets (tenant-owned): one row per sheet, from the moment its link was sent to somebody or
     *   the sheet came in through the recruiter's link. What the candidate wrote is encrypted in one column; name, mobile
     *   and email stand beside it for the list. candidate_id is set once the sheet belongs to a candidate;
     *   matched_candidate_id names an existing one it may belong to, until a recruiter decides.
     */
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->string('form_code', 16)->nullable()->after('photo_path');
            $table->unique(['tenant_id', 'form_code'], 'employees_form_code_unique');
        });

        Schema::create('candidate_information_sheets', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique('cand_info_sheets_public_unique');
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'cand_info_sheets_tenant_fk')->restrictOnDelete();
            $table->unsignedBigInteger('recruiter_id');
            $table->foreignId('requisition_id')->nullable()->constrained('recruitment_requisitions', indexName: 'cand_info_sheets_requisition_fk')->nullOnDelete();
            $table->foreignId('source_id')->nullable()->constrained('candidate_sources', indexName: 'cand_info_sheets_source_fk')->nullOnDelete();
            $table->unsignedBigInteger('candidate_id')->nullable();
            $table->foreignId('candidate_application_id')->nullable()->constrained('candidate_applications', indexName: 'cand_info_sheets_application_fk')->nullOnDelete();
            $table->foreignId('matched_candidate_id')->nullable()->constrained('candidates', indexName: 'cand_info_sheets_matched_fk')->nullOnDelete();
            $table->string('full_name')->nullable();
            $table->string('mobile', 20)->nullable();
            $table->string('email')->nullable();
            $table->longText('details_encrypted')->nullable();
            $table->string('photo_path')->nullable();
            $table->string('signature_path')->nullable();
            $table->string('resume_path')->nullable();
            $table->uuid('submission_key')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'submission_key'], 'cand_info_sheets_submission_unique');
            $table->index(['tenant_id', 'recruiter_id', 'submitted_at'], 'cand_info_sheets_recruiter_idx');
            $table->index(['tenant_id', 'candidate_id'], 'cand_info_sheets_candidate_idx');
            $table->foreign(['tenant_id', 'recruiter_id'], 'cand_info_sheets_recruiter_tfk')->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
            $table->foreign(['tenant_id', 'candidate_id'], 'cand_info_sheets_candidate_tfk')->references(['tenant_id', 'id'])->on('candidates')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('candidate_information_sheets');

        Schema::table('employees', function (Blueprint $table): void {
            $table->dropUnique('employees_form_code_unique');
            $table->dropColumn('form_code');
        });
    }
};
