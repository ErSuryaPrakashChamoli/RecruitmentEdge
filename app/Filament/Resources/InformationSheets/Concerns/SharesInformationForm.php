<?php

namespace App\Filament\Resources\InformationSheets\Concerns;

use App\Filament\Resources\InformationSheets\Actions\InformationSheetActions;
use App\Models\CandidateInformationSheet;
use Filament\Actions\Action;

/**
 * For a page that sends information forms: once sent, the link is shown to copy or pass on by WhatsApp as well.
 */
trait SharesInformationForm
{
    public function shareFormAction(): Action
    {
        return InformationSheetActions::share();
    }

    public function showFormLink(CandidateInformationSheet $sheet): void
    {
        $this->replaceMountedAction('shareForm', ['sheet' => $sheet->getKey()]);
    }
}
