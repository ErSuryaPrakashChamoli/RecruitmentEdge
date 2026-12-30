<?php

namespace App\Filament\Resources\CandidateJoinings\Actions;

use App\Enums\JoiningStatus;
use App\Enums\StatutoryItem;
use App\Filament\Resources\CandidateJoinings\CandidateJoiningResource;
use App\Filament\Resources\Offers\Schemas\HumiqPlacementFields;
use App\Models\CandidateJoining;
use App\Models\Offer;
use App\Models\User;
use App\Services\CandidateOnboardingService;
use App\Services\Integrations\Humiq\HumiqCatalogues;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqCorrection;
use App\Services\Integrations\Humiq\HumiqCorrections;
use App\Services\Integrations\Humiq\HumiqDocuments;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\OfferCompensation;
use App\Services\Salary\SalaryBreakup;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;

/**
 * "Hand over to HumIQ" (contract 1.1): approved by a member holding joining.confirm and offers.release, the candidate
 * in their team. On the joining page and on the candidate page.
 */
class HandOverToHumiqAction
{
    public static function make(): Action
    {
        return Action::make('handOverToHumiq')
            ->label(fn (CandidateJoining $record): string => HumiqHandovers::forJoining($record) !== null ? 'Send hand-over to HumIQ again' : 'Hand over to HumIQ')
            ->icon('heroicon-o-arrow-up-right')
            ->color('primary')
            ->visible(fn (CandidateJoining $record): bool => HumiqConnectionService::current() !== null
                // Owner, 2026-12-26: the last step, once the person is marked as joined. Handed over, it comes back only
                // when HumIQ needs it once more (owner, 2026-12-28).
                && (HumiqHandovers::forJoining($record) === null ? $record->status === JoiningStatus::Joined : app(HumiqCorrections::class)->needsSendingAgain($record))
                && self::mayApprove($record))
            ->requiresConfirmation(fn (): bool => ! HumiqPlacementFields::available())
            ->modalHeading('Hand over to HumIQ')
            ->modalDescription(fn (CandidateJoining $record): HtmlString => self::description($record))
            ->modalSubmitActionLabel('Approve and send')
            ->fillForm(function (CandidateJoining $record): array {
                // The approver chooses from what HumIQ has now.
                app(HumiqCatalogues::class)->refreshIfOld();

                return [...($record->offer?->only(array_keys(Offer::HUMIQ)) ?? []), 'humiq_position' => (array) $record->humiq_position];
            })
            ->schema([
                Section::make('Employment and salary in HumIQ')
                    ->columns(['default' => 1, 'md' => 2])
                    ->visible(fn (CandidateJoining $record): bool => $record->offer_id !== null && HumiqPlacementFields::available())
                    ->description('Chosen from HumIQ\'s own lists, so HumIQ works out the salary from exactly what you approve here.')
                    ->schema(HumiqPlacementFields::make(matching: true)),
            ])
            ->action(function (CandidateJoining $record, array $data): void {
                $actor = Filament::auth()->user();
                abort_unless($actor instanceof User, 403);

                try {
                    $handover = app(HumiqHandovers::class)->handOver($record, $actor, $data);
                } catch (DomainException $e) {
                    Notification::make()->title('Not handed over')->body($e->getMessage())->danger()->persistent()->send();

                    throw new Halt;
                }

                Notification::make()->title("Hand-over {$handover->reference} sent to HumIQ")->success()->send();
            });
    }

    /**
     * The pay HumIQ will receive, for the approver to check before it becomes a salary there.
     */
    private static function pay(CandidateJoining $joining): string
    {
        if (! Filament::auth()->user()?->can('compensation.view')) {
            return '';
        }

        $offer = $joining->offer;
        $variable = (float) $offer?->variable_salary;
        $bonus = (float) $offer?->joining_bonus;

        return '<br><br>'.e('CTC sent: '.OfferCompensation::describe((float) $offer?->offered_ctc)
            .($variable > 0 ? ', of which '.OfferCompensation::money($variable).' is variable pay' : '').'.'
            .($bonus > 0 ? ' Joining bonus '.OfferCompensation::money($bonus).', paid once on top.' : '')
            .' HumIQ works out the salary breakup from it with its own salary structure.'.self::settledForThisPerson($offer));
    }

    /**
     * What HumIQ has to have the same, or the pay slip differs from the offer: it receives the CTC, not the breakup. The
     * amounts typed for this person, the statutory items left out, and what is part of the CTC or over it where HumIQ has
     * it the other way until somebody chooses.
     */
    private static function settledForThisPerson(?Offer $offer): string
    {
        $breakup = $offer?->breakup();

        if ($breakup === null) {
            return '';
        }

        $typed = collect($offer->salary_options['amounts'] ?? [])
            ->map(fn (mixed $amount, string $key): ?array => $breakup->row($key))
            ->filter(fn (?array $row): bool => $row !== null && $row['monthly'] !== null)
            ->map(fn (array $row): string => $row['group'] === SalaryBreakup::FIGURE ? "{$row['label']} {$row['monthly']} (for the formulas)" : "{$row['label']} ".OfferCompensation::money($row['monthly']).' a month');
        $leftOut = array_map(fn (string $item): string => StatutoryItem::from($item)->shortLabel(), array_keys(array_filter($breakup->statutoryItems(), fn (bool $given): bool => ! $given)));

        $inside = array_filter([
            ($breakup->row('gratuity')['group'] ?? null) === SalaryBreakup::COMPANY ? 'gratuity (the company\'s setting)' : null,
            ($breakup->row('bonus')['group'] ?? null) === SalaryBreakup::COMPANY ? 'the statutory bonus (the salary structure)' : null,
            $breakup->variableInCtc && $breakup->variable > 0 ? 'variable pay (the salary structure)' : null,
        ]);
        $isOver = fn (string $key): bool => ($breakup->row($key)['group'] ?? null) === SalaryBreakup::OVER_CTC;
        // Over the CTC with the company's PF they go with it, there as here (owner, 2026-12-22).
        $over = match (true) {
            $isOver('pf_employer') => 'the company\'s PF (the salary structure)',
            $isOver('pf_charges') => 'the PF administration and insurance charges (the salary structure: PF admin & EDLI charges)',
            default => null,
        };

        return ($inside !== [] ? ' Part of the CTC on this offer, so it has to be in HumIQ too: '.Arr::join($inside, ', ', ' and ').'.' : '')
            .($over !== null ? " Over the CTC on this offer, so it has to be in HumIQ too: {$over}." : '')
            .($typed->isNotEmpty() ? " Enter in HumIQ for this person too: {$typed->implode(', ')}." : '')
            .($leftOut !== [] ? ' Not given on this offer: '.implode(', ', $leftOut).'. Switch it off for this person in HumIQ too.' : '');
    }

    /**
     * Which documents go and which stay behind, so that a letter filed under the wrong kind is seen before it is missed in
     * HumIQ (owner, 2026-12-30).
     */
    private static function documents(CandidateJoining $joining): string
    {
        $candidate = $joining->candidateApplication?->candidate;

        if ($candidate === null || $joining->offer === null) {
            return '';
        }

        $sent = collect(app(HumiqDocuments::class)->files($joining->offer, $candidate))->countBy('type')
            ->map(fn (int $files, string $type): string => HumiqCorrection::documentName($type).($files > 1 ? " ({$files})" : ''));
        $toSort = app(CandidateOnboardingService::class)->filesToSort($joining);
        $lost = HumiqDocuments::withoutFile($candidate);

        return '<br><br>'.e('Documents sent: '.($sent->isNotEmpty() ? $sent->implode(', ') : 'none').'. Salary and bank papers stay in RMS.')
            .($toSort > 0 ? '<br><br><strong>'.e(($toSort === 1 ? 'One file is' : "{$toSort} files are").' filed as Resume or Other, so HumIQ is not told what it holds. If it is a letter or a certificate, press "Sort" beside it under Documents first.').'</strong>' : '')
            .($lost !== [] ? '<br><br><strong>'.e('Not sent, because the file is no longer in the storage: '.implode(', ', $lost).'. Upload it again first.').'</strong>' : '');
    }

    private static function mayApprove(CandidateJoining $joining): bool
    {
        $actor = Filament::auth()->user();

        return $actor instanceof User && app(HumiqHandovers::class)->mayApprove($actor, $joining);
    }

    private static function description(CandidateJoining $joining): HtmlString
    {
        $problems = app(HumiqHandovers::class)->problems($joining->fresh() ?? $joining);

        if ($problems === []) {
            $awaited = app(HumiqCorrections::class)->open((int) $joining->candidate_application_id)->reject->isReplaced;
            $reminder = $awaited->isNotEmpty() ? '<br><br>'.e('HumIQ still waits for a new copy, which is not in RMS yet: '.$awaited->map->document()->unique()->join(', ', ' and ').'.') : '';

            return new HtmlString(e('RMS\'s steps are complete. HumIQ receives the candidate with all their onboarding details, the employment details, the accepted offer, the joining date and the documents, creates an upcoming joiner and tells HR. Your approval is recorded in RMS.').self::documents($joining).$reminder.self::pay($joining));
        }

        return new HtmlString(e('Not ready yet:').'<ul class="mt-2 list-disc ps-5 text-start">'.collect($problems)->map(fn (string $problem): string => '<li>'.e($problem).'</li>')->implode('').'</ul>'
            .'<p class="mt-3"><a class="underline" href="'.e(CandidateJoiningResource::getUrl('onboarding', ['record' => $joining])).'">Open the onboarding details</a></p>');
    }
}
