<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Calendar selection and granted scopes on a connection, and the calendar each mirrored
     * interview event lives in (so an event is updated or cancelled where it was created, even
     * after the interviewer chooses another calendar or the interview moves to another
     * interviewer). Existing events (calendar_id NULL) were all created in the then-only
     * calendar, `primary`, and are read that way — no data is rewritten.
     */
    public function up(): void
    {
        Schema::table('calendar_connections', function (Blueprint $table): void {
            $table->string('calendar_name')->nullable()->after('calendar_id');
            $table->json('granted_scopes')->nullable()->after('calendar_name');
        });

        Schema::table('interview_calendar_events', function (Blueprint $table): void {
            $table->string('calendar_id')->nullable()->after('provider');
        });
    }

    public function down(): void
    {
        Schema::table('interview_calendar_events', function (Blueprint $table): void {
            $table->dropColumn('calendar_id');
        });

        Schema::table('calendar_connections', function (Blueprint $table): void {
            $table->dropColumn(['calendar_name', 'granted_scopes']);
        });
    }
};
