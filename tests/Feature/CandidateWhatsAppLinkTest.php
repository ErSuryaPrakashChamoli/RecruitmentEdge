<?php

use App\Enums\JoiningStatus;
use App\Filament\Resources\CandidateApplications\CandidateApplicationResource;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Widgets\JoiningControlCenterWidget;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\Employee;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/*
 * WhatsApp needs the country code: without it, the Indian mobile 9710000123 is read as +971 0000123
 * (United Arab Emirates) and "isn't on WhatsApp".
 */

test('the WhatsApp link carries the country code however the number was saved', function (string $mobile, ?string $link): void {
    expect(Candidate::factory()->make(['mobile' => $mobile])->whatsAppUrl())->toBe($link);
})->with([
    'ten digits' => ['9710000123', 'https://wa.me/919710000123'],
    'spaces and dashes' => ['97100-00 123', 'https://wa.me/919710000123'],
    'with +91' => ['+91 97100 00123', 'https://wa.me/919710000123'],
    'with a leading 0' => ['09710000123', 'https://wa.me/919710000123'],
    'with 0091' => ['0091 9710000123', 'https://wa.me/919710000123'],
    'a number abroad' => ['+971 50 123 4567', 'https://wa.me/971501234567'],
    'none' => ['', null],
]);

test('every screen with a WhatsApp button opens the chat with the country code', function (): void {
    $this->seed(RolePermissionSeeder::class);
    $recruiter = Employee::factory()->create();
    $candidate = Candidate::factory()->create(['mobile' => '9710000123']);
    $application = CandidateApplication::factory()->create(['candidate_id' => $candidate->id, 'recruiter_id' => $recruiter->id]);
    CandidateJoining::factory()->create(['candidate_application_id' => $application->id, 'status' => JoiningStatus::Expected, 'expected_doj' => now()->addDay()]);
    actingAs(User::factory()->create(['employee_id' => $recruiter->id])->assignRole('chro'));

    $this->get(CandidateResource::getUrl('view', ['record' => $candidate]))->assertOk()->assertSee('"https://wa.me/919710000123?text=', false);
    $this->get(CandidateApplicationResource::getUrl('view', ['record' => $application]))->assertOk()->assertSee('"https://wa.me/919710000123?text=', false);
    Livewire::test(JoiningControlCenterWidget::class)->assertSeeHtml('"https://wa.me/919710000123?text=');
});
