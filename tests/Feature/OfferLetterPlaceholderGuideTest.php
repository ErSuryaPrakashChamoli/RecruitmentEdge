<?php

use App\Filament\Resources\OfferLetterTemplates\OfferLetterTemplateResource;
use App\Filament\Resources\OfferLetterTemplates\Pages\EditOfferLetterTemplate;
use App\Filament\Resources\OfferLetterTemplates\Pages\PlaceholderGuide;
use App\Models\Employee;
use App\Models\OfferLetterTemplate;
use App\Models\User;
use App\Services\OfferLetterPlaceholderGuide;
use App\Services\OfferLetterRenderer;
use Database\Seeders\RecruitmentReferenceDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\TemplateProcessor;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
});

function placeholderGuideUser(string $role): User
{
    $user = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
    $user->assignRole($role);
    actingAs($user);

    return $user;
}

/**
 * @return array<string, list<string>> the kind's key => the tags it lists, in their order
 */
function placeholderGuideTagsByKind(): array
{
    return collect(app(OfferLetterPlaceholderGuide::class)->kinds())
        ->mapWithKeys(fn (array $kind): array => [$kind['key'] => collect($kind['groups'])->flatMap(fn (array $group): array => array_column($group['placeholders'], 'tag'))->all()])
        ->all();
}

test('the guide lists every placeholder once, tables and pictures apart from words, and no word is left without a group', function (): void {
    $byKind = placeholderGuideTagsByKind();
    $groups = collect(app(OfferLetterPlaceholderGuide::class)->kinds())->firstWhere('key', OfferLetterPlaceholderGuide::WORDS)['groups'];

    expect($byKind[OfferLetterPlaceholderGuide::TABLES])->toBe(['salary_breakup', 'salary_annexure', 'signatures', 'consultant_categories'])
        ->and($byKind[OfferLetterPlaceholderGuide::PICTURES])->toBe(['company_logo', 'candidate_signature'])
        ->and([...$byKind[OfferLetterPlaceholderGuide::WORDS], ...$byKind[OfferLetterPlaceholderGuide::TABLES], ...$byKind[OfferLetterPlaceholderGuide::PICTURES]])->toEqualCanonicalizing(array_keys(OfferLetterRenderer::MERGE_TAGS))
        ->and(array_column($groups, 'title'))->toBe(['Candidate', 'Position', 'Offer and dates', 'Pay', 'Terms of joining', 'Category and target', 'Consultant engagement', 'Signing', 'Company']);
});

test('the guide page shows each kind with its rules and the placeholders to copy', function (): void {
    placeholderGuideUser('chro');

    $this->get(OfferLetterTemplateResource::getUrl('placeholders'))
        ->assertSeeInOrder(['Words', 'Terms of joining', '${probation_period}', 'Tables', 'Put it alone on a line of its own', '${salary_annexure}', 'Pictures', '${company_logo}'], escape: false);
});

test('only who may manage offer letter templates opens the guide', function (): void {
    placeholderGuideUser('manager');

    $this->get(OfferLetterTemplateResource::getUrl('placeholders'))->assertForbidden();
});

test('the templates list links to the guide', function (): void {
    placeholderGuideUser('chro');

    $this->get(OfferLetterTemplateResource::getUrl('index'))
        ->assertSee(OfferLetterTemplateResource::getUrl('placeholders'));
});

test('the guide downloads as a PDF', function (): void {
    placeholderGuideUser('chro');

    Livewire::test(PlaceholderGuide::class)
        ->callAction('downloadPdf')
        ->assertFileDownloaded('offer-letter-placeholders.pdf', contentType: 'application/pdf');

    expect(app(OfferLetterPlaceholderGuide::class)->pdf())->toStartWith('%PDF-');
});

test('the guide downloads as a Word file whose placeholders are whole, so each one can be copied into a letter', function (): void {
    placeholderGuideUser('chro');
    $path = sys_get_temp_dir().'/'.uniqid('placeholder-guide-').'.docx';

    Livewire::test(PlaceholderGuide::class)
        ->callAction('downloadWord')
        ->assertFileDownloaded('offer-letter-placeholders.docx');
    file_put_contents($path, app(OfferLetterPlaceholderGuide::class)->docx());

    expect((new TemplateProcessor($path))->getVariables())->toEqualCanonicalizing(array_keys(OfferLetterRenderer::MERGE_TAGS));

    unlink($path);
});

test('a Word file with an unknown placeholder is refused with a link to the guide', function (): void {
    $this->seed(RecruitmentReferenceDataSeeder::class);
    placeholderGuideUser('chro');
    $phpWord = new PhpWord;
    $phpWord->addSection()->addText('Your band is ${salary_band}');
    $path = sys_get_temp_dir().'/'.uniqid('word-upload-').'.docx';
    IOFactory::createWriter($phpWord, 'Word2007')->save($path);

    Livewire::test(EditOfferLetterTemplate::class, ['record' => OfferLetterTemplate::systemTemplate()->getKey()])
        ->callAction('uploadWordFile', data: ['file' => UploadedFile::fake()->createWithContent('offer-letter.docx', (string) file_get_contents($path))]);
    app(NotificationMailbox::class)->flush();
    $shown = new Notifications;
    $shown->mount();
    $shown->pullNotifications();
    $notice = $shown->notifications->first();

    expect($notice->getTitle())->toBe('Unknown placeholders in the Word file')
        ->and($notice->getBody())->toBe('These placeholders cannot be filled from an offer: ${salary_band}. The placeholder guide lists the ones you can use.')
        ->and(array_first($notice->getActions())->getUrl())->toBe(OfferLetterTemplateResource::getUrl('placeholders'));

    unlink($path);
});
