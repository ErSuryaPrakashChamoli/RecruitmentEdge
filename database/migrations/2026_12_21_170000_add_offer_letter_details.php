<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A full employment offer letter (expand only): how a letter looks (its design and footer), and the terms it names that
     * RMS had no field for, such as probation, notice and who signs (App\Services\OfferLetterDetails). The letter keeps the
     * usual values, an offer what is different for its person. Letters and offers there are stay as they are.
     */
    public function up(): void
    {
        Schema::table('offer_letter_templates', function (Blueprint $table): void {
            $table->string('design', 20)->default('plain')->after('attach_breakup');
            $table->string('footer', 150)->nullable()->after('design');
            $table->json('letter_details')->nullable()->after('footer');
        });

        Schema::table('offers', function (Blueprint $table): void {
            $table->json('letter_details')->nullable()->after('offer_letter_body');
        });

        Schema::table('offer_revisions', function (Blueprint $table): void {
            $table->json('letter_details')->nullable()->after('offer_letter_body');
        });
    }

    public function down(): void
    {
        Schema::table('offer_revisions', fn (Blueprint $table) => $table->dropColumn('letter_details'));
        Schema::table('offers', fn (Blueprint $table) => $table->dropColumn('letter_details'));
        Schema::table('offer_letter_templates', fn (Blueprint $table) => $table->dropColumn(['design', 'footer', 'letter_details']));
    }
};
