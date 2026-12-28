<?php

namespace App\Filament\Support;

use App\Enums\AssetRequestStatus;
use App\Enums\HumiqJoiningStatus;
use App\Filament\Actions\OpenFileAction;
use App\Filament\Resources\JoiningAssetRequests\JoiningAssetRequestResource;
use App\Models\CandidateJoining;
use App\Models\Department;
use App\Models\HireSeparation;
use App\Models\User;
use App\Services\Metrics\MetricPeriod;
use Closure;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * What the asset team reads about a person joining or joined (owner's request, 2026-12-23), the same on Upcoming Joiners,
 * Employee Assets and Joiner Assets: their photo (from the information form), name and position, employee ID, department
 * and location, HumIQ team (the owner's "cluster"), manager, the assets and the separation. Never their pay or contact
 * details. Each column reads the joining through `$joining`, from whatever record the table lists.
 */
final class JoinerColumns
{
    /**
     * What the columns read, from a joining.
     *
     * @var list<string>
     */
    public const array RELATIONS = [
        'candidateApplication.candidate.latestInformationSheet',
        'candidateApplication.candidate.humiqEmployeeLink',
        'candidateApplication.candidate.employee',
        'candidateApplication.recruiter',
        'candidateApplication.requisition.designation',
        'candidateApplication.requisition.department',
        'candidateApplication.requisition.location',
        'candidateApplication.requisition.reportingManager',
        'candidateApplication.requisition.hiringManager',
        'candidateApplication.requisition.workShift',
        'reportingManager',
        'shift',
        'assetRequest',
        'separation',
    ];

    /**
     * RELATIONS read from a record that holds the joining in `$prefix` ("joining").
     *
     * @return list<string>
     */
    public static function relations(?string $prefix = null): array
    {
        return array_map(fn (string $relation): string => $prefix !== null ? "{$prefix}.{$relation}" : $relation, self::RELATIONS);
    }

    /**
     * @param  Closure(Model): CandidateJoining  $joining
     */
    public static function person(Closure $joining, string $name = 'candidateApplication.candidate.full_name'): TextColumn
    {
        return TextColumn::make($name)
            ->label('Name')
            ->html()
            ->formatStateUsing(fn (Model $record) => view('filament.tables.columns.person-name', [
                'name' => $joining($record)->candidateApplication?->candidate?->full_name ?? '—',
                'subtitle' => $joining($record)->candidateApplication?->requisition?->designation?->name,
                'photo' => self::photoUrl($joining($record)),
            ]))
            ->searchable();
    }

    /**
     * The code HumIQ gave the employee, or RMS's own employee code without HumIQ.
     *
     * @param  Closure(Model): CandidateJoining  $joining
     */
    public static function employeeCode(Closure $joining): TextColumn
    {
        return TextColumn::make('employee_code')
            ->label('Employee ID')
            ->state(fn (Model $record): ?string => $joining($record)->employeeCode())
            ->placeholder('—')
            ->copyable()
            ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $query): Builder => $query
                ->whereHas(self::path($query, 'candidateApplication.candidate.humiqEmployeeLink'), fn (Builder $link): Builder => $link->where('joining_status', HumiqJoiningStatus::Joined->value)->where('humiq_employee_code', 'like', "%{$search}%"))
                ->orWhereHas(self::path($query, 'candidateApplication.candidate.employee'), fn (Builder $employee): Builder => $employee->where('employee_code', 'like', "%{$search}%"))));
    }

    /**
     * @param  Closure(Model): CandidateJoining  $joining
     */
    public static function department(Closure $joining): TextColumn
    {
        return TextColumn::make('department')
            ->label('Department')
            ->state(fn (Model $record): ?string => $joining($record)->candidateApplication?->requisition?->department?->name)
            ->description(fn (Model $record): ?string => $joining($record)->candidateApplication?->requisition?->location?->name)
            ->placeholder('—');
    }

    /**
     * HumIQ's team chosen for the person on the joining.
     *
     * @param  Closure(Model): CandidateJoining  $joining
     */
    public static function team(Closure $joining): TextColumn
    {
        return TextColumn::make('humiq_team')
            ->label('Team')
            ->state(fn (Model $record): ?string => $joining($record)->humiqChoiceName('team'))
            ->placeholder('—');
    }

    /**
     * @param  Closure(Model): CandidateJoining  $joining
     */
    public static function reportsTo(Closure $joining): TextColumn
    {
        return TextColumn::make('reports_to')
            ->label('Reports to')
            ->state(fn (Model $record): ?string => $joining($record)->managerOnJoining()?->fullName())
            ->placeholder('—');
    }

    /**
     * The last working day of someone leaving or gone, with the separation's state and reason.
     *
     * @param  Closure(Model): CandidateJoining  $joining
     */
    public static function exit(Closure $joining): TextColumn
    {
        return TextColumn::make('exit_date')
            ->label('Exit date')
            ->state(fn (Model $record) => $joining($record)->separation?->last_working_day)
            ->date()
            ->description(fn (Model $record): ?string => self::exitNote($joining($record)->separation))
            ->placeholder('—');
    }

    /**
     * "Leaving · Resignation · Awaiting HumIQ" or "Left · …".
     */
    public static function exitNote(?HireSeparation $separation): ?string
    {
        if ($separation?->last_working_day === null) {
            return null;
        }

        $leaving = $separation->last_working_day->toDateString() >= MetricPeriod::now()->toDateString();

        return ($leaving ? 'Leaving' : 'Left').' · '.$separation->kindLabel().' · '.$separation->status->label();
    }

    /**
     * Where the person's assets stand: "Not asked yet" while nobody asked the asset team.
     *
     * @param  Closure(Model): CandidateJoining  $joining
     */
    public static function assetStatus(Closure $joining): TextColumn
    {
        return TextColumn::make('asset_status')
            ->label('Assets')
            ->badge()
            ->state(fn (Model $record): string => $joining($record)->assetRequest?->status->label() ?? 'Not asked yet')
            ->color(fn (Model $record): string => $joining($record)->assetRequest?->status->color() ?? 'gray')
            ->description(fn (Model $record): ?string => $joining($record)->assetRequest?->status === AssetRequestStatus::Revoked ? null : $joining($record)->assetRequest?->itemSummary());
    }

    /**
     * The person's department, on a list of joinings.
     */
    public static function departmentFilter(): SelectFilter
    {
        return SelectFilter::make('department')
            ->label('Department')
            ->options(fn (): array => Department::query()->orderBy('name')->pluck('name', 'id')->all())
            ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                ? $query->whereHas('candidateApplication.requisition', fn (Builder $requisition): Builder => $requisition->where('department_id', $data['value']))
                : $query);
    }

    /**
     * The asset request of the joining, where the asset team answers it; nothing to open while nobody asked.
     */
    public static function requestUrl(CandidateJoining $joining): ?string
    {
        $request = $joining->assetRequest;

        return $request !== null && (bool) Filament::auth()->user()?->can('view', $request) ? JoiningAssetRequestResource::getUrl('view', ['record' => $request]) : null;
    }

    /**
     * The photo from the person's information form, for whoever may see it (CandidateInformationSheetPolicy::openPhoto).
     */
    public static function photoUrl(CandidateJoining $joining): ?string
    {
        $sheet = $joining->candidateApplication?->candidate?->latestInformationSheet;
        $user = Filament::auth()->user();

        if (blank($sheet?->photo_path) || ! $user instanceof User || ! $user->can('openPhoto', $sheet)) {
            return null;
        }

        return OpenFileAction::url((string) $sheet->photo_path);
    }

    /**
     * A relation of the joining, as the table's own model reaches it.
     */
    private static function path(Builder $query, string $relation): string
    {
        return $query->getModel() instanceof CandidateJoining ? $relation : "joining.{$relation}";
    }
}
