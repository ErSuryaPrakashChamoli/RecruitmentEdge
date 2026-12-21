<?php

namespace App\Filament\Resources\SalaryApprovals\Pages;

use App\Enums\SalaryApprovalStatus;
use App\Filament\Resources\SalaryApprovals\SalaryApprovalResource;
use App\Models\User;
use App\Services\SalaryApprovals\SalaryApprovals;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListSalaryApprovals extends ListRecords
{
    protected static string $resource = SalaryApprovalResource::class;

    public const string WAITING_FOR_YOU = 'waiting_for_you';

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $waiting = $this->waitingIds();

        return [
            self::WAITING_FOR_YOU => Tab::make('Waiting for you')
                ->badge(count($waiting) ?: null)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('salary_approvals.id', $waiting)),
            'in_progress' => Tab::make('In progress')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('salary_approvals.status', SalaryApprovalStatus::Pending)),
            'all' => Tab::make('All'),
        ];
    }

    /**
     * Somebody with nothing to decide, such as the recruiter who sent one, starts with what is on its way.
     */
    public function getDefaultActiveTab(): string|int|null
    {
        return $this->waitingIds() !== [] ? self::WAITING_FOR_YOU : 'in_progress';
    }

    /**
     * @return list<int>
     */
    private function waitingIds(): array
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return once(fn (): array => app(SalaryApprovals::class)->waitingFor($user));
    }
}
