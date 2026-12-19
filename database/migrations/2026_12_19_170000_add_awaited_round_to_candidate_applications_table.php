<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The interview round the recruiter chose for the candidate (InterviewRoundNumber). The application
 * stays where it is until that round was held. Null when no round was chosen, as for every
 * application from before this column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('candidate_applications', function (Blueprint $table) {
            $table->unsignedTinyInteger('awaited_round')->nullable()->after('pipeline_stage_id');
        });
    }

    public function down(): void
    {
        Schema::table('candidate_applications', function (Blueprint $table) {
            $table->dropColumn('awaited_round');
        });
    }
};
