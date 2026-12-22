<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The email (SMTP) check of the staff panel (expand only; owner's request, 2026-12-22): mail_checks (tenant-owned)
     * keeps each connection test and test email an administrator ran, with the settings they were run with (never the
     * password), the answer and the SMTP conversation (sign-in lines masked), and the mail errors the application ran
     * into while sending its own email. A repeated error is counted on one row instead of being written again.
     */
    public function up(): void
    {
        Schema::create('mail_checks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'mail_checks_tenant_fk')->restrictOnDelete();
            $table->string('kind', 24);
            $table->string('outcome', 24);
            $table->string('mailer', 40);
            $table->string('host')->nullable();
            $table->unsignedInteger('port')->nullable();
            $table->string('encryption', 60)->nullable();
            $table->string('username')->nullable();
            $table->string('from_address')->nullable();
            $table->string('recipient')->nullable();
            $table->text('message');
            $table->string('hint', 1000)->nullable();
            $table->text('smtp_log')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->char('fingerprint', 40)->nullable();
            $table->unsignedInteger('occurrences')->default(1);
            $table->timestamp('last_seen_at')->nullable();
            $table->unsignedBigInteger('checked_by')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'mail_checks_tenant_id_key');
            $table->index(['tenant_id', 'fingerprint'], 'mail_checks_fingerprint_idx');
            $table->index(['tenant_id', 'created_at'], 'mail_checks_created_idx');
            $table->foreign('checked_by', 'mail_checks_checked_by_fk')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_checks');
    }
};
