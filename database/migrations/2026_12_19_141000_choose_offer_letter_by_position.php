<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which offer letter goes to whom (expand only):
     *
     * - offer_letter_templates.applies_to: the positions a letter is for (employment types, departments, designations,
     *   locations); attach_breakup: whether the salary breakup goes with it as an annexure;
     * - offer_revisions.offer_letter_template_id: the letter is a term of the offer, so a revision carries the choice. The
     *   revisions recorded so far get the letter their offer has, so releasing one does not change it.
     */
    public function up(): void
    {
        Schema::table('offer_letter_templates', function (Blueprint $table): void {
            $table->json('applies_to')->nullable()->after('file_path');
            $table->boolean('attach_breakup')->default(true)->after('applies_to');
        });

        Schema::table('offer_revisions', function (Blueprint $table): void {
            $table->unsignedBigInteger('offer_letter_template_id')->nullable()->after('expected_joining_date');
            $table->foreign('offer_letter_template_id', 'offer_revisions_template_fk')->references('id')->on('offer_letter_templates')->nullOnDelete();
        });

        DB::table('offers')->whereNotNull('offer_letter_template_id')->select(['id', 'offer_letter_template_id'])->orderBy('id')
            ->each(fn (object $offer) => DB::table('offer_revisions')->where('offer_id', $offer->id)->update(['offer_letter_template_id' => $offer->offer_letter_template_id]));
    }

    public function down(): void
    {
        Schema::table('offer_revisions', function (Blueprint $table): void {
            $table->dropForeign('offer_revisions_template_fk');
            $table->dropColumn('offer_letter_template_id');
        });

        Schema::table('offer_letter_templates', function (Blueprint $table): void {
            $table->dropColumn(['applies_to', 'attach_breakup']);
        });
    }
};
