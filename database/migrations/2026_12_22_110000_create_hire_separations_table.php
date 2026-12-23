<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const string PERMISSION = 'separations.raise';

    /**
     * The roles (by immutable key) that raise separations from the start: the recruiter for their own hires, and the
     * managers above them. A role made by the client's administrator, such as a Hiring Manager, is given it there.
     */
    private const array ROLE_KEYS = ['chro', 'vp_hr', 'manager', 'assistant_manager', 'recruiter'];

    /**
     * Separations of hires (expand only; owner's request, 2026-12-22): hire_separations (tenant-owned) keeps that a person
     * who joined through RMS has left, raised in RMS (sent to HumIQ for approval, full and final settlement and the
     * closing of the employment) or in HumIQ (told to RMS), with how early they left (high, medium or normal alert), and
     * what HumIQ did with it. The permission separations.raise is new; the roles above receive it in every tenant. Never
     * syncs, never removes. Fresh installs get it from RolePermissionSeeder.
     */
    public function up(): void
    {
        Schema::create('hire_separations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'hire_separations_tenant_fk')->restrictOnDelete();
            $table->string('reference', 32);
            $table->unsignedBigInteger('candidate_joining_id');
            $table->unsignedBigInteger('candidate_application_id');
            $table->unsignedBigInteger('candidate_id');
            $table->string('source', 10);
            $table->string('status', 20);
            $table->string('reason', 24);
            $table->string('humiq_type', 40)->nullable();
            $table->text('remarks')->nullable();
            $table->date('joined_on');
            $table->date('last_working_day');
            $table->unsignedInteger('days_served');
            $table->string('alert', 10);
            $table->unsignedBigInteger('raised_by')->nullable();
            $table->string('raised_by_name', 150)->nullable();
            $table->timestamp('raised_at');
            $table->string('humiq_exit_number', 64)->nullable();
            $table->string('humiq_note', 500)->nullable();
            $table->timestamp('humiq_updated_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->string('withdrawal_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'hire_separations_tenant_id_key');
            $table->unique(['tenant_id', 'reference'], 'hire_separations_reference_unique');
            $table->unique(['tenant_id', 'humiq_exit_number'], 'hire_separations_exit_number_unique');
            $table->index(['tenant_id', 'status'], 'hire_separations_status_idx');
            $table->index(['tenant_id', 'candidate_joining_id'], 'hire_separations_joining_idx');
            $table->foreign(['tenant_id', 'candidate_joining_id'], 'hire_separations_joining_tfk')->references(['tenant_id', 'id'])->on('candidate_joinings')->restrictOnDelete();
            $table->foreign(['tenant_id', 'candidate_application_id'], 'hire_separations_application_tfk')->references(['tenant_id', 'id'])->on('candidate_applications')->restrictOnDelete();
            $table->foreign(['tenant_id', 'candidate_id'], 'hire_separations_candidate_tfk')->references(['tenant_id', 'id'])->on('candidates')->restrictOnDelete();
            $table->foreign('raised_by', 'hire_separations_raised_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('withdrawn_by', 'hire_separations_withdrawn_by_fk')->references('id')->on('users')->nullOnDelete();
        });

        DB::table('permissions')->insertOrIgnore(['name' => self::PERMISSION, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        $permissionId = DB::table('permissions')->where('name', self::PERMISSION)->where('guard_name', 'web')->value('id');

        foreach (DB::table('roles')->whereIn('key', self::ROLE_KEYS)->pluck('id') as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('hire_separations');
    }
};
