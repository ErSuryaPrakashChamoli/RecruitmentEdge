<?php

namespace App\Filament\Resources\RecruitmentRequisitions\Pages;

use App\Enums\Entitlement;
use App\Enums\RequisitionStatus;
use App\Filament\Concerns\HasSavedTableViews;
use App\Filament\Resources\RecruitmentRequisitions\RecruitmentRequisitionResource;
use App\Services\Entitlements\EntitlementService;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Database\Eloquent\Builder;

class ListRecruitmentRequisitions extends ListRecords
{
    use HasSavedTableViews;

    protected static string $resource = RecruitmentRequisitionResource::class;

    /**
     * @var array<string, int>|null
     */
    private ?array $tabCounts = null;

    /**
     * One tab per status, and Overdue: the open ones past their closing date, which are also under Open.
     *
     * @return array<string, Tab>
     */
    #[Unexposed]
    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All')->badge(fn (): ?int => $this->tabCount('all'))->badgeColor('gray'),
            'open' => $this->statusTab(RequisitionStatus::Open),
            'overdue' => Tab::make('Overdue')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->pastClosingDate())
                ->excludeQueryWhenResolvingRecord()
                ->badge(fn (): ?int => $this->tabCount('overdue'))
                ->badgeColor('danger'),
            'pending_approval' => $this->statusTab(RequisitionStatus::PendingApproval),
            'approved' => $this->statusTab(RequisitionStatus::Approved),
            'on_hold' => $this->statusTab(RequisitionStatus::OnHold),
            'draft' => $this->statusTab(RequisitionStatus::Draft),
            'closed' => $this->statusTab(RequisitionStatus::Closed),
            'cancelled' => $this->statusTab(RequisitionStatus::Cancelled),
        ];
    }

    /**
     * The tab decides the status from here on: a status filter left over from a link or a saved view would
     * otherwise empty the list.
     */
    #[Unexposed]
    public function updatedActiveTab(): void
    {
        foreach (['tableFilters', 'tableDeferredFilters'] as $filters) {
            data_set($this->{$filters}, 'status.value', null);
            data_set($this->{$filters}, 'past_closing_date.isActive', false);
        }

        parent::updatedActiveTab();
    }

    protected function getHeaderActions(): array
    {
        return [
            ...$this->savedTableViewActions(),
            // SaaS-3: unavailable (with the reason) when the tenant's plan allows no more active
            // requisitions; the service refuses it anyway.
            CreateAction::make()
                ->disabled(fn (): bool => ! app(EntitlementService::class)->canAdd(Entitlement::RequisitionsActiveMax))
                ->tooltip(fn (): ?string => app(EntitlementService::class)->canAdd(Entitlement::RequisitionsActiveMax) ? null : Entitlement::RequisitionsActiveMax->unavailableMessage()),
        ];
    }

    /**
     * A row whose status somebody else has just changed is still found when its button is pressed, so the action
     * itself says no; who may see it is decided by the resource's query, not by the tab.
     */
    private function statusTab(RequisitionStatus $status): Tab
    {
        return Tab::make($status->label())
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->where($query->qualifyColumn('status'), $status))
            ->excludeQueryWhenResolvingRecord()
            ->badge(fn (): ?int => $this->tabCount($status->value))
            ->badgeColor($status->color());
    }

    /**
     * How many of the requisitions the viewer may see are under a tab; null (no badge) when there are none.
     */
    private function tabCount(string $tab): ?int
    {
        if ($this->tabCounts === null) {
            $byStatus = RecruitmentRequisitionResource::getEloquentQuery()
                ->toBase()
                ->selectRaw('status, count(*) as aggregate')
                ->groupBy('status')
                ->pluck('aggregate', 'status')
                ->map(fn (mixed $count): int => (int) $count);

            $this->tabCounts = [
                ...$byStatus->all(),
                'all' => $byStatus->sum(),
                'overdue' => RecruitmentRequisitionResource::getEloquentQuery()->pastClosingDate()->count(),
            ];
        }

        return ($this->tabCounts[$tab] ?? 0) ?: null;
    }
}
