<?php

use App\Enums\IncentiveCalculationStatus;
use App\Filament\Resources\RecruiterIncentivePayments\RecruiterIncentivePaymentResource;
use App\Models\Employee;
use App\Models\RecruiterIncentiveCalculation;
use App\Models\RecruiterIncentivePayment;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
});

test('the payout history lists payments for people allowed to see incentives', function (string $role): void {
    $recruiter = Employee::factory()->create();
    $calculation = RecruiterIncentiveCalculation::factory()->create([
        'employee_id' => $recruiter->id,
        'status' => IncentiveCalculationStatus::Paid,
    ]);
    RecruiterIncentivePayment::factory()->create([
        'recruiter_incentive_calculation_id' => $calculation->id,
        'payment_reference' => 'NEFT-PAYOUT-77',
    ]);

    $user = User::factory()->create(['employee_id' => $role === 'recruiter' ? $recruiter->id : Employee::factory()->create()->id]);
    $user->assignRole($role);
    actingAs($user);

    $this->get(RecruiterIncentivePaymentResource::getUrl('index'))
        ->assertOk()
        ->assertSee('NEFT-PAYOUT-77');
})->with(['chro', 'recruiter']);
