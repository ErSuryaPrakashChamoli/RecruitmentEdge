<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner's request (2026-12-29): each person chooses, and can change at any time, which app the phone, WhatsApp and email
 * icons open. Empty means the usual one (RecruiterContact::app()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->string('contact_call_app', 30)->nullable();
            $table->string('contact_whatsapp_app', 30)->nullable();
            $table->string('contact_email_app', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('employees', fn (Blueprint $table) => $table->dropColumn(['contact_call_app', 'contact_whatsapp_app', 'contact_email_app']));
    }
};
