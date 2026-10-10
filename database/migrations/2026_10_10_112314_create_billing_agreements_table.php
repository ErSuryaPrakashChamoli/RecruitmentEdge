<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Programme Phase 2 (PB-006, decision PD-03): a tenant's commercial agreement — the negotiated
     * price (with the list price and any discount it came from), contract reference, term, renewal
     * and payment terms of one customer's deal. Proposed by one operator, approved by another, then
     * applied to the tenant's subscription; its terms never change afterwards (an amendment is a new
     * agreement that supersedes it). At most one agreement in force per tenant: is_current true,
     * unique per tenant; every other keeps null. Never deleted: commercial evidence, retained when a
     * tenant is purged (config platform.deletion.retain_tables).
     *
     * billing_subscriptions.billing_agreement_id: the agreement whose terms the subscription bills.
     *
     * Additive only: a new table and one nullable column, nothing backfilled. Existing contract
     * subscriptions keep working as before, with no agreement.
     */
    public function up(): void
    {
        Schema::create('billing_agreements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('reference', 120);
            $table->foreignId('plan_version_id')->constrained('plan_versions')->restrictOnDelete();
            $table->char('currency', 3);
            $table->string('interval', 10);
            $table->unsignedBigInteger('list_amount_minor')->nullable();
            $table->unsignedSmallInteger('discount_basis_points')->nullable();
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedSmallInteger('payment_terms_days')->default(0);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('renewal', 20);
            $table->unsignedSmallInteger('notice_days')->nullable();
            $table->string('status', 20);
            $table->boolean('is_current')->nullable();
            $table->unsignedBigInteger('supersedes_id')->nullable();
            $table->text('notes')->nullable();
            $table->string('proposal_reason', 255);
            $table->foreignId('proposed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('proposed_at');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_reason', 255)->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'billing_agreements_tenant_id_key');
            $table->unique(['tenant_id', 'reference'], 'billing_agreements_reference_unique');
            $table->unique(['tenant_id', 'is_current'], 'billing_agreements_current_unique');
            $table->index(['status', 'starts_on'], 'billing_agreements_status_start_idx');
            $table->foreign(['tenant_id', 'supersedes_id'], 'billing_agreements_supersedes_tfk')->references(['tenant_id', 'id'])->on('billing_agreements')->restrictOnDelete();
        });

        Schema::table('billing_subscriptions', function (Blueprint $table): void {
            $table->unsignedBigInteger('billing_agreement_id')->nullable()->after('billing_price_id');
            $table->foreign(['tenant_id', 'billing_agreement_id'], 'billing_subscriptions_agreement_tfk')->references(['tenant_id', 'id'])->on('billing_agreements')->restrictOnDelete();
        });
    }

    /**
     * Development only: a production rollback is a backup restore (docs/runbooks/failed-migration.md).
     */
    public function down(): void
    {
        Schema::table('billing_subscriptions', function (Blueprint $table): void {
            $table->dropForeign('billing_subscriptions_agreement_tfk');
            $table->dropColumn('billing_agreement_id');
        });

        Schema::dropIfExists('billing_agreements');
    }
};
