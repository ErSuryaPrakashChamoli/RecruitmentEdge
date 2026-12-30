<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Documents are checked one by one and sent back together (expand only):
     *
     * - send_back_reason: what the recruiter found wrong, kept until they send all such documents back at once;
     * - sent_back_at: when the candidate was asked for a new copy, which has to be newer than that.
     */
    public function up(): void
    {
        Schema::table('candidate_documents', function (Blueprint $table): void {
            $table->string('send_back_reason', 300)->nullable()->after('rejection_reason');
            $table->timestamp('sent_back_at')->nullable()->after('send_back_reason');
        });
    }

    public function down(): void
    {
        Schema::table('candidate_documents', function (Blueprint $table): void {
            $table->dropColumn(['send_back_reason', 'sent_back_at']);
        });
    }
};
