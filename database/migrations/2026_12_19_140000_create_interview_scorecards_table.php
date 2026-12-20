<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What each kind of interview round is rated on (expand only):
     *
     * - interview_scorecards (tenant-owned): a round type such as "HR Round" with its factors and their weightage, how
     *   much the round counts in the final rating, and the minimum it needs on its own. Every tenant gets the starter
     *   set below, to be changed under Interview Ratings;
     * - interviews.scorecard_id: the round type chosen for the interview. Rounds already named after a starter type are
     *   linked to it; round_name stays as the name shown;
     * - interview_feedback: the round type, the factors and weightage the ratings were given under (kept, so a later
     *   change never alters them), and the resulting percentage. Feedback given so far carries its 1–10 score over.
     */
    private const array STARTER_SCORECARDS = [
        ['GENERAL', 'General Interview', [['technical', 'Technical', 25], ['communication', 'Communication', 25], ['problem_solving', 'Problem Solving', 25], ['culture_fit', 'Culture Fit', 25]]],
        ['HR-ROUND', 'HR Round', [['communication', 'Communication', 30], ['attitude_and_motivation', 'Attitude and Motivation', 25], ['culture_fit', 'Culture Fit', 25], ['salary_and_notice_period_fit', 'Salary and Notice Period Fit', 20]]],
        ['HIRING-MANAGER-ROUND', 'Hiring Manager Round', [['job_knowledge', 'Job Knowledge', 35], ['relevant_experience', 'Relevant Experience', 25], ['problem_solving', 'Problem Solving', 25], ['ownership', 'Ownership', 15]]],
        ['SALES-ROUND', 'Sales Round', [['selling_skills', 'Selling Skills', 35], ['communication', 'Communication', 25], ['customer_handling', 'Customer Handling', 25], ['product_knowledge', 'Product Knowledge', 15]]],
        ['OPERATIONS-ROUND', 'Operations Round', [['process_knowledge', 'Process Knowledge', 35], ['problem_solving', 'Problem Solving', 25], ['planning', 'Planning', 25], ['teamwork', 'Teamwork', 15]]],
        ['FINAL-ROUND', 'Final Round', [['overall_suitability', 'Overall Suitability', 40], ['growth_potential', 'Growth Potential', 30], ['culture_fit', 'Culture Fit', 30]]],
    ];

    public function up(): void
    {
        Schema::create('interview_scorecards', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('name');
            $table->string('code', 64);
            $table->string('description', 500)->nullable();
            $table->json('factors');
            $table->unsignedSmallInteger('weight')->default(50);
            $table->unsignedTinyInteger('pass_percent')->nullable();
            $table->boolean('is_default')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'code'], 'interview_scorecards_tenant_code_unique');
        });

        Schema::table('interviews', function (Blueprint $table): void {
            $table->foreignId('scorecard_id')->nullable()->after('round_name')->constrained('interview_scorecards')->nullOnDelete();
        });

        Schema::table('interview_feedback', function (Blueprint $table): void {
            $table->foreignId('scorecard_id')->nullable()->after('ratings')->constrained('interview_scorecards')->nullOnDelete();
            $table->json('scorecard_snapshot')->nullable()->after('scorecard_id');
            $table->decimal('score_percent', 5, 2)->nullable()->after('scorecard_snapshot');
        });

        $this->addStarterScorecards();

        DB::table('interview_feedback')->whereNotNull('score')->update(['score_percent' => DB::raw('score * 10')]);
    }

    public function down(): void
    {
        Schema::table('interview_feedback', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('scorecard_id');
            $table->dropColumn(['scorecard_snapshot', 'score_percent']);
        });

        Schema::table('interviews', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('scorecard_id');
        });

        Schema::dropIfExists('interview_scorecards');
    }

    private function addStarterScorecards(): void
    {
        foreach (DB::table('tenants')->orderBy('id')->pluck('id') as $tenantId) {
            foreach (self::STARTER_SCORECARDS as $position => [$code, $name, $factors]) {
                $scorecardId = DB::table('interview_scorecards')->insertGetId([
                    'tenant_id' => $tenantId,
                    'name' => $name,
                    'code' => $code,
                    'factors' => json_encode(array_map(fn (array $factor): array => ['key' => $factor[0], 'name' => $factor[1], 'weight' => $factor[2], 'description' => null], $factors)),
                    'weight' => 50,
                    'is_default' => $code === 'GENERAL',
                    'sort_order' => $position + 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('interviews')->where('tenant_id', $tenantId)->where('round_name', $name)->update(['scorecard_id' => $scorecardId]);
            }
        }
    }
};
