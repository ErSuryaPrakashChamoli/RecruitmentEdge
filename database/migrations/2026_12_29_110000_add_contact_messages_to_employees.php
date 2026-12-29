<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner's request (2026-12-29): every recruiter writes their own ready WhatsApp message and email. Empty means the
 * company's wording (RecruiterContact::wording()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->text('contact_whatsapp_message')->nullable();
            $table->text('contact_email_message')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('employees', fn (Blueprint $table) => $table->dropColumn(['contact_whatsapp_message', 'contact_email_message']));
    }
};
