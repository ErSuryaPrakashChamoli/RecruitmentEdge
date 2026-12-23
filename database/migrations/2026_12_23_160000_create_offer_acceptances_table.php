<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The candidate signs the offer they accept (owner, 2026-12-23), expand only:
     *
     * - offer_acceptances (tenant-owned): who accepted which letter, the consent they ticked, the picture of their signature,
     *   and the copy of the letter with their signature in it, once it is made;
     * - offer_letters.signable_path and offer_letter_conversions.signable_path: the issued letter with the candidate's places
     *   to sign still open, from which their signed copy is made. Empty for letters issued before.
     */
    public function up(): void
    {
        Schema::create('offer_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'offer_acceptances_tenant_fk')->restrictOnDelete();
            $table->unsignedBigInteger('offer_id');
            $table->unsignedBigInteger('offer_letter_id');
            $table->unsignedInteger('revision');
            $table->string('consent', 500);
            $table->string('signature_path');
            $table->char('signature_sha256', 64);
            $table->string('proved_by', 20);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestamp('signed_at');
            $table->string('signed_letter_status', 20);
            $table->string('signed_letter_path')->nullable();
            $table->char('signed_letter_sha256', 64)->nullable();
            $table->unsignedBigInteger('signed_letter_size')->nullable();
            $table->string('error')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'offer_acceptances_tenant_id_key');
            $table->unique(['tenant_id', 'offer_id', 'revision'], 'offer_acceptances_offer_revision_unique');
            $table->foreign(['tenant_id', 'offer_id'], 'offer_acceptances_offer_tfk')->references(['tenant_id', 'id'])->on('offers')->restrictOnDelete();
            $table->foreign(['tenant_id', 'offer_letter_id'], 'offer_acceptances_letter_tfk')->references(['tenant_id', 'id'])->on('offer_letters')->restrictOnDelete();
        });

        Schema::table('offer_letters', function (Blueprint $table): void {
            $table->string('signable_path')->nullable()->after('file_path');
        });

        Schema::table('offer_letter_conversions', function (Blueprint $table): void {
            $table->string('signable_path')->nullable()->after('document_path');
        });
    }

    public function down(): void
    {
        Schema::table('offer_letter_conversions', fn (Blueprint $table) => $table->dropColumn('signable_path'));
        Schema::table('offer_letters', fn (Blueprint $table) => $table->dropColumn('signable_path'));
        Schema::dropIfExists('offer_acceptances');
    }
};
