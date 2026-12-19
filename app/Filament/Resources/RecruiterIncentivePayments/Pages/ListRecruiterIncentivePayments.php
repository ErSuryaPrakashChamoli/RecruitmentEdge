<?php

namespace App\Filament\Resources\RecruiterIncentivePayments\Pages;

use App\Filament\Resources\RecruiterIncentivePayments\RecruiterIncentivePaymentResource;
use Filament\Resources\Pages\ListRecords;

/**
 * Read-only: payments are recorded from Incentive Calculations (IncentiveApprovalService::pay()),
 * so this list offers no create button.
 */
class ListRecruiterIncentivePayments extends ListRecords
{
    protected static string $resource = RecruiterIncentivePaymentResource::class;
}
