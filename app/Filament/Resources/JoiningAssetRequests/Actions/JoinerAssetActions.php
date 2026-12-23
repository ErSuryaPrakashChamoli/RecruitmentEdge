<?php

namespace App\Filament\Resources\JoiningAssetRequests\Actions;

use App\Enums\AssetRequestStatus;
use App\Enums\JoinerAsset;
use App\Enums\JoiningStatus;
use App\Filament\Concerns\GuardsDomainExceptions;
use App\Models\CandidateJoining;
use App\Models\JoiningAssetRequest;
use App\Models\User;
use App\Services\JoiningAssetService;
use App\Services\Metrics\MetricPeriod;
use App\Services\Notices\AssetNotices;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * The buttons of a new joiner's asset request: the recruiter asks for the assets (or changes what was asked) from the
 * joining; the asset team says they are ready, or not yet with why and by when. JoiningAssetService decides.
 */
class JoinerAssetActions
{
    use GuardsDomainExceptions;

    /**
     * What most new joiners need; the recruiter takes away or adds rows.
     */
    private const array USUAL_ASSETS = [JoinerAsset::Laptop, JoinerAsset::EmailAccount, JoinerAsset::IdCard];

    /**
     * On a joining: ask the asset team to have the person's assets ready for the first day.
     */
    public static function askAction(): Action
    {
        return Action::make('askForAssets')
            ->label('Ask for assets')
            ->icon(Heroicon::OutlinedComputerDesktop)
            ->color('gray')
            ->visible(fn (CandidateJoining $record): bool => $record->isToCome() && $record->assetRequest === null && (bool) auth()->user()?->can('update', $record))
            ->modalHeading(fn (CandidateJoining $record): string => 'Assets for '.($record->candidateApplication?->candidate?->full_name ?? 'the new joiner'))
            ->modalDescription(fn (CandidateJoining $record): string => self::askDescription($record))
            ->modalSubmitActionLabel('Send to the asset team')
            ->fillForm(fn (): array => ['items' => array_map(fn (JoinerAsset $asset): array => ['asset' => $asset->value, 'details' => null], self::USUAL_ASSETS)])
            ->schema(self::requestFields())
            ->action(function (CandidateJoining $record, array $data): void {
                self::guarded('The asset team was not asked', fn () => app(JoiningAssetService::class)->raise($record, self::user(), $data['items'] ?? [], $data['notes'] ?? null));

                Notification::make()->title('The asset team has been asked')->body('You will be told when the assets are ready, or why not.')->success()->send();
            });
    }

    /**
     * On a joining: change what was asked. Once the assets were ready, the asset team is asked again.
     */
    public static function changeAction(): Action
    {
        return Action::make('changeAssets')
            ->label('Change asset request')
            ->icon(Heroicon::OutlinedComputerDesktop)
            ->color('gray')
            ->visible(fn (CandidateJoining $record): bool => $record->isToCome()
                && $record->assetRequest !== null
                && $record->assetRequest->status !== AssetRequestStatus::Revoked
                && (bool) auth()->user()?->can('update', $record))
            ->modalHeading('Change the assets asked for')
            ->modalDescription(fn (CandidateJoining $record): ?string => $record->assetRequest?->status === AssetRequestStatus::Ready
                ? 'The asset team has these assets ready. Changing the list asks them again and clears what they wrote down as given.'
                : null)
            ->modalSubmitActionLabel('Save and tell the asset team')
            ->fillForm(fn (CandidateJoining $record): array => [
                'items' => collect($record->assetRequest?->items ?? [])->map(fn (array $item): array => ['asset' => $item['asset'] ?? null, 'details' => $item['details'] ?? null])->all(),
                'notes' => $record->assetRequest?->notes,
            ])
            ->schema(self::requestFields())
            ->action(function (CandidateJoining $record, array $data): void {
                self::guarded('The request was not changed', fn () => app(JoiningAssetService::class)->change($record->assetRequest, self::user(), $data['items'] ?? [], $data['notes'] ?? null));

                Notification::make()->title('The asset team has the new list')->success()->send();
            });
    }

    /**
     * For the asset team: the assets are ready, with what was given for each.
     */
    public static function markReadyAction(): Action
    {
        return Action::make('assetsReady')
            ->label('Assets ready')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (JoiningAssetRequest $record): bool => self::mayAnswer($record))
            ->modalHeading(fn (JoiningAssetRequest $record): string => 'Assets ready for '.($record->joining?->candidateApplication?->candidate?->full_name ?? 'the new joiner'))
            ->modalDescription('The recruiter is told, and can then complete the joining.')
            ->modalSubmitActionLabel('Assets are ready')
            ->fillForm(fn (JoiningAssetRequest $record): array => self::handoverFill($record))
            ->schema([
                self::givenRepeater(),
                self::officialEmailInput(),
                Textarea::make('note')->label('Note for the recruiter')->placeholder('Optional, e.g. where to collect them')->rows(2)->maxLength(1000),
            ])
            ->action(function (JoiningAssetRequest $record, array $data): void {
                self::guarded('Not saved', fn () => app(JoiningAssetService::class)->markReady($record, self::user(), self::given($data), $data['note'] ?? null, $data['official_email'] ?? null));

                Notification::make()->title('Marked ready')->body('The recruiter has been told.')->success()->send();
            });
    }

    /**
     * For the asset team, once the assets are ready: put right what was given (a serial number noted later) or add the
     * official email set up after the first day.
     */
    public static function updateHandoverAction(): Action
    {
        return Action::make('updateHandover')
            ->label('Update what was given')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->visible(fn (JoiningAssetRequest $record): bool => $record->status === AssetRequestStatus::Ready && (bool) auth()->user()?->can('prepare', $record))
            ->modalHeading(fn (JoiningAssetRequest $record): string => 'What '.($record->joining?->candidateApplication?->candidate?->full_name ?? 'the person').' was given')
            ->modalDescription('Kept with the assets they hold, so that they can be taken back when they leave. Nobody is notified.')
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (JoiningAssetRequest $record): array => self::handoverFill($record))
            ->schema([self::givenRepeater(), self::officialEmailInput()])
            ->action(function (JoiningAssetRequest $record, array $data): void {
                self::guarded('Not saved', fn () => app(JoiningAssetService::class)->updateHandover($record, self::user(), self::given($data), $data['official_email'] ?? null));

                Notification::make()->title('Saved')->success()->send();
            });
    }

    /**
     * @return array{allocated: list<array{asset: string, given: mixed}>, official_email: string|null}
     */
    private static function handoverFill(JoiningAssetRequest $record): array
    {
        return [
            'allocated' => collect($record->items ?? [])->values()->map(fn (array $item): array => [
                'asset' => (JoinerAsset::tryFrom((string) ($item['asset'] ?? ''))?->label() ?? 'Other').(filled($item['details'] ?? null) ? " ({$item['details']})" : ''),
                'given' => $item['allocated'] ?? null,
            ])->all(),
            'official_email' => $record->official_email,
        ];
    }

    private static function givenRepeater(): Repeater
    {
        return Repeater::make('allocated')
            ->label('What was given')
            ->helperText('Optional: the asset tag, serial number or account for each, so that it can be taken back later.')
            ->addable(false)
            ->deletable(false)
            ->reorderable(false)
            ->table([TableColumn::make('Asset'), TableColumn::make('Given')])
            ->compact()
            ->schema([
                TextInput::make('asset')->label('Asset')->disabled()->dehydrated(false),
                TextInput::make('given')->label('Given')->placeholder('e.g. Dell Latitude 5420, SN 4411')->maxLength(200),
            ]);
    }

    private static function officialEmailInput(): TextInput
    {
        return TextInput::make('official_email')
            ->label('Official email')
            ->email()
            ->maxLength(255)
            ->placeholder('e.g. asha.rao@company.com')
            ->helperText('Optional: the work address you set up for them.');
    }

    /**
     * What was given for each item, in the order of the items.
     *
     * @param  array<string, mixed>  $data
     * @return list<string|null>
     */
    private static function given(array $data): array
    {
        return collect($data['allocated'] ?? [])->values()->map(fn (array $row): ?string => $row['given'] ?? null)->all();
    }

    /**
     * For the asset team: not ready yet, why, and by when.
     */
    public static function markNotReadyAction(): Action
    {
        return Action::make('assetsNotReady')
            ->label('Not ready yet')
            ->icon(Heroicon::OutlinedClock)
            ->color('warning')
            ->visible(fn (JoiningAssetRequest $record): bool => self::mayAnswer($record))
            ->modalHeading('The assets are not ready yet')
            ->modalDescription(fn (JoiningAssetRequest $record): string => 'The recruiter is told why and when.'
                .($record->joining?->expected_doj !== null ? ' The person joins on '.$record->joining->expected_doj->format('d M Y').'.' : ''))
            ->modalSubmitActionLabel('Tell the recruiter')
            ->fillForm(fn (JoiningAssetRequest $record): array => ['reason' => $record->not_ready_reason, 'ready_by' => $record->ready_expected_on?->toDateString()])
            ->schema([
                Textarea::make('reason')->label('Why not?')->placeholder('e.g. The laptops arrive from the vendor on Monday.')->required()->rows(2)->maxLength(500),
                DatePicker::make('ready_by')->label('Ready by')->required()->native(false)->minDate(fn (): string => MetricPeriod::now()->toDateString()),
            ])
            ->action(function (JoiningAssetRequest $record, array $data): void {
                self::guarded('Not saved', fn () => app(JoiningAssetService::class)->markNotReady($record, self::user(), (string) $data['reason'], $data['ready_by'] ?? null));

                Notification::make()->title('The recruiter has been told')->success()->send();
            });
    }

    /**
     * @return array<int, mixed>
     */
    private static function requestFields(): array
    {
        return [
            Repeater::make('items')
                ->label('Assets')
                ->addActionLabel('Add an asset')
                ->reorderable(false)
                ->minItems(1)
                ->maxItems(20)
                ->table([TableColumn::make('Asset')->markAsRequired(), TableColumn::make('Details')])
                ->compact()
                ->schema([
                    Select::make('asset')->label('Asset')->options(JoinerAsset::options())->required()->native(false),
                    TextInput::make('details')->label('Details')->placeholder('e.g. i5, 16 GB; Tally and CRM; the "Other" item')->maxLength(200),
                ]),
            Textarea::make('notes')->label('Notes for the asset team')->placeholder('Optional, e.g. first day at the Noida office')->rows(2)->maxLength(1000),
        ];
    }

    private static function askDescription(CandidateJoining $record): string
    {
        $line = AssetNotices::joinerLine($record).' The asset team is told by email and in RMS, and answers here.';

        if (app(AssetNotices::class)->assetTeam()->isEmpty()) {
            $line .= ' Nobody holds the asset permission yet: ask your administrator to invite the asset team with the "Asset Team" role.';
        }

        return $line;
    }

    private static function mayAnswer(JoiningAssetRequest $record): bool
    {
        return $record->status->isWaiting()
            && in_array($record->joining?->status, [JoiningStatus::Expected, JoiningStatus::Confirmed, JoiningStatus::Joined], true)
            && (bool) auth()->user()?->can('prepare', $record);
    }

    private static function user(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
