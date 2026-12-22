<?php

namespace App\Services\TemplateLibrary;

use App\Enums\CandidateStage;
use App\Enums\CommunicationChannel;
use App\Enums\OfferLetterDesign;
use App\Enums\OfferLetterTemplateFormat;
use App\Enums\RequisitionStatus;
use App\Enums\TemplateLibraryCategory;
use App\Enums\TemplateStatus;
use App\Models\AuditLog;
use App\Models\CandidateSource;
use App\Models\CommunicationTemplate;
use App\Models\Employee;
use App\Models\JobPosting;
use App\Models\OfferLetterTemplate;
use App\Models\OfferLetterTemplateVersion;
use App\Models\RecruitmentPipelineTemplate;
use App\Models\RecruitmentRejectionReason;
use App\Models\RecruitmentRequisition;
use App\Models\RecruitmentStage;
use App\Models\User;
use App\Services\Communication\CommunicationTemplateService;
use App\Services\Communication\TemplateRenderer;
use App\Services\Distribution\JobDistributionService;
use App\Services\OfferLetterRenderer;
use App\Services\PipelineTemplateService;
use App\Services\StageConfigurationService;
use App\Services\Tenancy\TenantCache;
use Closure;
use DomainException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Copies Template Library entries into the current tenant, through the service that owns each kind
 * of record. A template is made of parts (a message per channel, a source, a reason, a letter, a
 * pipeline) and only the parts the workspace does not have yet are created: adding twice never
 * duplicates, and nothing that exists, customised, inactive or archived, is ever changed.
 *
 * Who may add what is the record's own policy (create). One person adds at a time per tenant, so
 * two clicks at once cannot both find a part missing.
 */
class TemplateLibraryService
{
    private const string AUDIT_REASON = 'Added from the Template Library';

    public function __construct(
        private readonly TemplateLibraryCatalog $catalog,
        private readonly CommunicationTemplateService $messages,
        private readonly PipelineTemplateService $pipelines,
        private readonly StageConfigurationService $stages,
        private readonly JobDistributionService $postings,
        private readonly TemplateRenderer $renderer,
    ) {}

    /**
     * The templates of a category with how much of each the workspace already has.
     *
     * @return Collection<string, array<string, mixed>> each template plus `total` and `missing` (part counts)
     */
    public function overview(TemplateLibraryCategory $category): Collection
    {
        $existing = $category->isInstallable() ? $this->existingIdentities($category) : [];

        return $this->catalog->templates($category)->map(function (array $template) use ($category, $existing): array {
            $parts = $category->isInstallable() ? $this->parts($category, $template) : [];

            return [...$template, 'total' => count($parts), 'missing' => count($this->missing($parts, $existing))];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function template(TemplateLibraryCategory $category, string $key): array
    {
        return $this->catalog->templates($category)->get($key) ?? throw new DomainException('This template is not in the library.');
    }

    /**
     * Adds the parts of a template the workspace does not have yet.
     *
     * @return int how many records were created
     */
    public function add(User $actor, TemplateLibraryCategory $category, string $key): int
    {
        $this->authorize($actor, $category);
        $template = $this->template($category, $key);

        return $this->oneAtATime(fn (): int => $this->createMissing($actor, $category, $template));
    }

    /**
     * Adds every template of a category. One that cannot be added does not stop the others.
     *
     * @return array{added: int, failed: array<string, string>} records created, and the reason per template name
     */
    public function addAll(User $actor, TemplateLibraryCategory $category): array
    {
        $this->authorize($actor, $category);

        return $this->oneAtATime(function () use ($actor, $category): array {
            $result = ['added' => 0, 'failed' => []];

            foreach ($this->catalog->templates($category) as $template) {
                try {
                    $result['added'] += $this->createMissing($actor, $category, $template);
                } catch (DomainException $e) {
                    $result['failed'][$template['name']] = $e->getMessage();
                }
            }

            return $result;
        });
    }

    /**
     * Starts a draft advert for an open position from a library job description. The title is the
     * position's own designation; an advert that exists is never replaced.
     */
    public function draftPosting(User $actor, string $key, RecruitmentRequisition $requisition): JobPosting
    {
        $template = $this->template(TemplateLibraryCategory::JobDescriptions, $key);

        Gate::forUser($actor)->authorize('create', JobPosting::class);
        Gate::forUser($actor)->authorize('view', $requisition);

        return $this->oneAtATime(function () use ($actor, $template, $requisition): JobPosting {
            if ($requisition->status !== RequisitionStatus::Open) {
                throw new DomainException('Only an approved, Open position can be advertised.');
            }

            if ($requisition->jobPosting()->exists()) {
                throw new DomainException('This position already has an advert. Open it to change the text.');
            }

            return AuditLog::withReason(self::AUDIT_REASON, fn (): JobPosting => $this->postings->savePosting($requisition, [
                'title' => $requisition->designation?->name ?? $template['name'],
                'summary' => $template['summary'],
                'description' => $template['description'],
            ], $actor->employee));
        });
    }

    /**
     * What a template looks like, ready for the preview: values the application fills in are shown
     * as their name in [brackets].
     *
     * @return array<string, mixed>
     */
    public function preview(TemplateLibraryCategory $category, string $key): array
    {
        $template = $this->template($category, $key);

        return match ($category) {
            TemplateLibraryCategory::Messages => ['kind' => 'messages', 'messages' => array_map(fn (CommunicationChannel $channel): array => [
                'channel' => $channel->label(),
                'subject' => $channel->supportsSubject() ? $this->renderer->preview($template['subject']) : null,
                'body' => $this->renderer->preview($this->bodyFor($template, $channel)),
            ], $template['channels'])],
            TemplateLibraryCategory::OfferLetters => ['kind' => 'letter', 'html' => OfferLetterRenderer::example($template['body'])],
            TemplateLibraryCategory::Pipelines => ['kind' => 'stages', 'stages' => collect($template['stages'])->map(fn (?int $hours, string $code): array => [
                'name' => TemplateLibraryCatalog::EXTRA_STAGES[$code]['name'] ?? CandidateStage::from($code)->label(),
                'hours' => $hours ?? TemplateLibraryCatalog::EXTRA_STAGES[$code]['sla_hours'] ?? null,
            ])->values()->all()],
            TemplateLibraryCategory::CandidateSources, TemplateLibraryCategory::RejectionReasons => ['kind' => 'list', 'rows' => array_map(fn (array $record): array => ['name' => $record['name'], 'detail' => null], $template['records'])],
            TemplateLibraryCategory::Automation => ['kind' => 'list', 'rows' => array_map(fn (array $recipe): array => ['name' => $recipe['name'], 'detail' => $recipe['description']], $template['recipes'])],
            TemplateLibraryCategory::ImportFiles => ['kind' => 'columns', 'columns' => $template['headings']],
            TemplateLibraryCategory::JobDescriptions => ['kind' => 'job', 'summary' => $template['summary'], 'description' => $template['description']],
        };
    }

    private function authorize(User $actor, TemplateLibraryCategory $category): void
    {
        if (! $category->isInstallable()) {
            throw new DomainException("{$category->label()} are not added with one click.");
        }

        Gate::forUser($actor)->authorize('create', $category->model());
    }

    /**
     * The lock is taken before any transaction opens, so the reads that decide what is missing see
     * what the previous holder committed.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function oneAtATime(Closure $work): mixed
    {
        try {
            return Cache::lock(TenantCache::key('template-library'), 60)->block(10, $work);
        } catch (LockTimeoutException) {
            throw new DomainException('Someone else is adding templates right now. Please try again in a moment.');
        }
    }

    /**
     * @param  array<string, mixed>  $template
     */
    private function createMissing(User $actor, TemplateLibraryCategory $category, array $template): int
    {
        return DB::transaction(function () use ($actor, $category, $template): int {
            $missing = $this->missing($this->parts($category, $template), $this->existingIdentities($category));

            AuditLog::withReason(self::AUDIT_REASON, function () use ($missing, $actor): void {
                foreach ($missing as $part) {
                    $part['create']($actor->employee);
                }
            });

            return count($missing);
        });
    }

    /**
     * The records a template becomes. A part is in the workspace when any of its identities is.
     *
     * @param  array<string, mixed>  $template
     * @return array<int, array{identities: array<int, string>, create: Closure(?Employee): mixed}>
     */
    private function parts(TemplateLibraryCategory $category, array $template): array
    {
        return match ($category) {
            TemplateLibraryCategory::Messages => array_map(fn (CommunicationChannel $channel): array => [
                'identities' => [$this->identity('message', "{$template['key']}|{$channel->value}")],
                'create' => fn (?Employee $actor) => $this->messages->create([
                    'key' => $template['key'],
                    'name' => $channel === CommunicationChannel::Email ? $template['name'] : "{$template['name']} ({$channel->label()})",
                    'channel' => $channel,
                    'subject' => $channel->supportsSubject() ? $template['subject'] : null,
                    'body' => $this->bodyFor($template, $channel),
                    'description' => $template['use_when'],
                    // Never Active: an active automatic message starts going to candidates at once.
                    'status' => TemplateStatus::Draft,
                ], $actor),
            ], $template['channels']),
            TemplateLibraryCategory::OfferLetters => [[
                'identities' => [$this->identity('name', $template['name']), $this->identity('body', md5($template['body']))],
                'create' => fn (?Employee $actor) => OfferLetterTemplate::query()->create([
                    'name' => $template['name'],
                    'format' => OfferLetterTemplateFormat::RichText,
                    'body' => $template['body'],
                    'design' => $template['design'] ?? OfferLetterDesign::Plain,
                    'footer' => $template['footer'] ?? null,
                    'company_signatures' => 1,
                    'is_active' => true,
                    'is_default' => false,
                    'created_by' => $actor?->id,
                ]),
            ]],
            TemplateLibraryCategory::Pipelines => [[
                'identities' => [$this->identity('slug', $template['key']), ...array_map(fn (string $name): string => $this->identity('name', $name), [$template['name'], ...$template['aliases']])],
                'create' => fn (?Employee $actor) => $this->pipelines->create(
                    ['name' => $template['name'], 'slug' => $template['key'], 'description' => $template['use_when']],
                    $this->stageRows($template['stages'], $actor),
                    $actor,
                ),
            ]],
            TemplateLibraryCategory::CandidateSources => array_map(fn (array $record): array => [
                'identities' => $this->masterDataIdentities($record),
                'create' => fn () => CandidateSource::query()->create([...array_intersect_key($record, array_flip(['code', 'name'])), 'is_active' => true]),
            ], $template['records']),
            TemplateLibraryCategory::RejectionReasons => array_map(fn (array $record): array => [
                'identities' => $this->masterDataIdentities($record),
                'create' => fn () => RecruitmentRejectionReason::query()->create([...array_intersect_key($record, array_flip(['code', 'name', 'category'])), 'is_active' => true]),
            ], $template['records']),
            default => [],
        };
    }

    /**
     * What the workspace already has, archived and inactive records included.
     *
     * @return array<string, true>
     */
    private function existingIdentities(TemplateLibraryCategory $category): array
    {
        $masterData = fn (CandidateSource|RecruitmentRejectionReason $record): array => $this->masterDataIdentities(['code' => $record->code, 'name' => $record->name, 'aliases' => []]);

        $identities = match ($category) {
            TemplateLibraryCategory::Messages => CommunicationTemplate::query()->where('language', 'en')->get(['id', 'key', 'channel'])
                ->map(fn (CommunicationTemplate $message): array => [$this->identity('message', "{$message->key}|{$message->channel->value}")]),
            // A letter has no key of its own: it is recognised by name, and after a rename by the
            // library's wording, which its version history keeps even when the text is edited too.
            TemplateLibraryCategory::OfferLetters => OfferLetterTemplate::query()->get(['id', 'name', 'body'])
                ->map(fn (OfferLetterTemplate $letter): array => [$this->identity('name', $letter->name), $this->identity('body', md5((string) $letter->body))])
                ->concat(OfferLetterTemplateVersion::query()->where('version', 1)->get(['id', 'body'])
                    ->map(fn (OfferLetterTemplateVersion $version): array => [$this->identity('body', md5((string) $version->body))])),
            TemplateLibraryCategory::Pipelines => RecruitmentPipelineTemplate::query()->get(['id', 'name', 'slug'])
                ->map(fn (RecruitmentPipelineTemplate $pipeline): array => [$this->identity('slug', $pipeline->slug), $this->identity('name', $pipeline->name)]),
            TemplateLibraryCategory::CandidateSources => CandidateSource::withTrashed()->get(['id', 'code', 'name'])->map($masterData),
            TemplateLibraryCategory::RejectionReasons => RecruitmentRejectionReason::withTrashed()->get(['id', 'code', 'name'])->map($masterData),
            default => collect(),
        };

        return array_fill_keys($identities->collapse()->all(), true);
    }

    /**
     * @param  array<int, array{identities: array<int, string>, create: Closure(?Employee): mixed}>  $parts
     * @param  array<string, true>  $existing
     * @return array<int, array{identities: array<int, string>, create: Closure(?Employee): mixed}>
     */
    private function missing(array $parts, array $existing): array
    {
        return array_values(array_filter($parts, fn (array $part): bool => array_intersect_key(array_flip($part['identities']), $existing) === []));
    }

    /**
     * @param  array{code: string, name: string, aliases: array<int, string>}  $record
     * @return array<int, string>
     */
    private function masterDataIdentities(array $record): array
    {
        return [$this->identity('code', (string) $record['code']), ...array_map(fn (string $name): string => $this->identity('name', $name), [(string) $record['name'], ...$record['aliases']])];
    }

    private function identity(string $kind, string $value): string
    {
        return $kind.':'.Str::lower(Str::squish($value));
    }

    /**
     * @param  array<string, mixed>  $template
     */
    private function bodyFor(array $template, CommunicationChannel $channel): string
    {
        return $channel === CommunicationChannel::Email ? $template['body'] : $template['short'];
    }

    /**
     * Library stages by code, creating the ones this workspace does not have. A stage that exists is
     * used as the organisation configured it.
     *
     * @param  array<string, int|null>  $stages  stage code => hours allowed in the stage
     * @return array<int, array{recruitment_stage_id: int, sla_hours: int|null}>
     */
    private function stageRows(array $stages, ?Employee $actor): array
    {
        $this->stages->ensureSystemStages();
        $library = RecruitmentStage::query()->whereIn('code', array_keys($stages))->get()->keyBy('code');

        return collect($stages)->map(fn (?int $hours, string $code): array => [
            'recruitment_stage_id' => ($library->get($code) ?? $this->stages->create(['code' => $code, ...TemplateLibraryCatalog::EXTRA_STAGES[$code]], $actor))->id,
            'sla_hours' => $hours,
        ])->values()->all();
    }
}
