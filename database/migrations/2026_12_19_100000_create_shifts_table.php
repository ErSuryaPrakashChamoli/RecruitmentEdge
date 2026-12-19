<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Shifts as master data (expand only):
     *
     * - shifts (tenant-owned): name, code, type and timings as HumIQ's shift master keeps them, so the same shift has
     *   the same code in both. Attendance rules (grace, absence, overtime) stay in HumIQ;
     * - recruitment_requisitions.shift_id: the shift chosen from that list. Every shift typed as text so far becomes a
     *   shift of its tenant (without timings, which nobody entered) and its requisitions are linked to it. The old
     *   `shift` text column is no longer read or written; a later release drops it.
     */
    public function up(): void
    {
        Schema::create('shifts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('name');
            $table->string('code', 32);
            $table->string('type', 16)->default('fixed');
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->unsignedSmallInteger('full_day_minutes')->default(480);
            $table->unsignedSmallInteger('break_minutes')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'code'], 'shifts_tenant_code_unique');
        });

        Schema::table('recruitment_requisitions', function (Blueprint $table): void {
            $table->foreignId('shift_id')->nullable()->after('shift')->constrained('shifts')->nullOnDelete();
        });

        $this->linkTypedShifts();
    }

    public function down(): void
    {
        Schema::table('recruitment_requisitions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('shift_id');
        });

        Schema::dropIfExists('shifts');
    }

    private function linkTypedShifts(): void
    {
        $typed = DB::table('recruitment_requisitions')->whereNotNull('shift')->where('shift', '<>', '')
            ->orderBy('tenant_id')->orderBy('shift')->distinct()->get(['tenant_id', 'shift']);

        // "General Shift" and "general  shift" are one shift.
        foreach ($typed->groupBy(fn (object $row): string => $row->tenant_id.'|'.Str::lower(Str::squish($row->shift))) as $spellings) {
            $tenantId = $spellings->first()->tenant_id;
            $name = Str::squish($spellings->first()->shift);

            if ($name === '') {
                continue;
            }

            $shiftId = DB::table('shifts')->insertGetId([
                'tenant_id' => $tenantId,
                'name' => $name,
                'code' => $this->freeCode($tenantId, $name),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('recruitment_requisitions')->where('tenant_id', $tenantId)->whereIn('shift', $spellings->pluck('shift'))->update(['shift_id' => $shiftId]);
        }
    }

    private function freeCode(int $tenantId, string $name): string
    {
        $base = Str::upper(Str::limit(Str::slug($name), 28, '')) ?: 'SHIFT';
        $code = $base;

        for ($number = 2; DB::table('shifts')->where('tenant_id', $tenantId)->where('code', $code)->exists(); $number++) {
            $code = "{$base}-{$number}";
        }

        return $code;
    }
};
