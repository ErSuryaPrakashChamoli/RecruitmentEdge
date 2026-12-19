<?php

namespace Database\Seeders;

use App\Enums\ShiftType;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Location;
use App\Models\Shift;
use Illuminate\Database\Seeder;

/**
 * Baseline organizational reference data so Administration screens and demo employees have
 * something real to select from. Not exhaustive — HR can add more from Administration.
 * Matched by code including archived rows (Phase 8.6), so an archived record is never recreated.
 */
class OrganizationSeeder extends Seeder
{
    public function run(): void
    {
        Location::withTrashed()->firstOrCreate(
            ['code' => 'HO'],
            ['name' => 'Head Office', 'city' => 'Bengaluru', 'state' => 'Karnataka', 'country' => 'India', 'is_active' => true],
        );

        // The codes and timings HumIQ's own demo data uses.
        $shifts = [
            'GEN' => ['name' => 'General', 'start_time' => '09:00:00', 'end_time' => '18:00:00', 'break_minutes' => 60],
            'NIGHT' => ['name' => 'Night', 'start_time' => '22:00:00', 'end_time' => '07:00:00', 'break_minutes' => 60],
            'FLEX' => ['name' => 'Flexible', 'type' => ShiftType::Flexible],
        ];

        foreach ($shifts as $code => $shift) {
            Shift::withTrashed()->firstOrCreate(['code' => $code], ['type' => ShiftType::Fixed, 'full_day_minutes' => 480, 'is_active' => true, ...$shift]);
        }

        $department = Department::withTrashed()->firstOrCreate(
            ['code' => 'TA'],
            ['name' => 'Talent Acquisition', 'is_active' => true],
        );

        $designations = [
            'CHRO' => 'DSG-CHRO',
            'VP - HR' => 'DSG-VPHR',
            'Recruitment Manager' => 'DSG-MGR',
            'Assistant Manager - Recruitment' => 'DSG-AM',
            'Recruiter' => 'DSG-RCT',
        ];

        foreach ($designations as $name => $code) {
            Designation::withTrashed()->firstOrCreate(
                ['code' => $code],
                ['name' => $name, 'department_id' => $department->id, 'is_active' => true],
            );
        }
    }
}
