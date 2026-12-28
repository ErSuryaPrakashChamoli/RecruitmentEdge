<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner's request (2026-12-28): each person's own number, WhatsApp and email for candidates, saved by themselves in My
 * Profile. Apart from employees.mobile and email, which HR keeps and which may be private.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->string('contact_mobile', 20)->nullable();
            $table->string('contact_whatsapp', 20)->nullable();
            $table->string('contact_email')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('employees', fn (Blueprint $table) => $table->dropColumn(['contact_mobile', 'contact_whatsapp', 'contact_email']));
    }
};
