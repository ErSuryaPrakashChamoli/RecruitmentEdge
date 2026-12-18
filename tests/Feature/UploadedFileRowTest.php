<?php

use App\Filament\Pages\Profile;
use App\Filament\Resources\Candidates\Pages\CreateCandidate;
use App\Filament\Resources\Candidates\Pages\ViewCandidate;
use App\Filament\Resources\Candidates\RelationManagers\DocumentsRelationManager;
use App\Http\Controllers\PrivateFileController;
use App\Models\Candidate;
use App\Models\CandidateDocument;
use App\Models\Employee;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\FileUpload;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);

    $user = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
    $user->assignRole('chro');
    actingAs($user);
});

test('an uploaded resume shows as a row that opens on click, not as a picture', function (): void {
    Livewire::test(CreateCandidate::class)
        ->assertFormFieldExists('resume_path', fn (FileUpload $field): bool => ! $field->isPreviewable()
            && $field->isOpenable()
            && array_key_exists('x-on:click', $field->getExtraAlpineAttributes()));
});

test('a profile photo keeps its picture', function (): void {
    Livewire::test(Profile::class)
        ->assertFormFieldExists('photo', fn (FileUpload $field): bool => $field->isPreviewable()
            && ! array_key_exists('x-on:click', $field->getExtraAlpineAttributes()));
});

test('a resume opens in a new window from the candidate page through a link the browser may use', function (): void {
    Storage::disk(PrivateFileController::DISK)->put('resumes/asha.pdf', '%PDF-1.4');
    $candidate = Candidate::factory()->create(['resume_path' => 'resumes/asha.pdf']);

    $component = Livewire::test(ViewCandidate::class, ['record' => $candidate->getRouteKey()])
        ->callAction(TestAction::make('openFile')->schemaComponent('resume_path'));

    $script = collect($component->effects['xjs'] ?? [])->pluck('expression')->implode(' ');
    preg_match("/window\.open\('([^']+)', '_blank'/", $script, $matches);

    $this->get(stripslashes(json_decode('"'.($matches[1] ?? '').'"') ?? ''))->assertOk();
});

test('a document without a file offers nothing to open', function (): void {
    $candidate = Candidate::factory()->create();
    $withFile = CandidateDocument::factory()->create(['candidate_id' => $candidate->id, 'file_path' => 'candidate-documents/id.pdf']);
    $withoutFile = CandidateDocument::factory()->create(['candidate_id' => $candidate->id, 'file_path' => null]);

    Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $candidate, 'pageClass' => ViewCandidate::class])
        ->assertActionVisible(TestAction::make('openFile')->table($withFile))
        ->assertActionHidden(TestAction::make('openFile')->table($withoutFile));
});
