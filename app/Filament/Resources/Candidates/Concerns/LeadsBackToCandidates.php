<?php

namespace App\Filament\Resources\Candidates\Concerns;

use App\Filament\Resources\Candidates\CandidateResource;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Livewire\Livewire;

/**
 * Opening a candidate the signed-in person does not reach (given to another team since, a colleague's link, another
 * person signed in on the same browser) leads to the candidates list with the reason, not to a bare 404 page (owner,
 * 2026-12-25). The record is still read only through CandidateResource's scope, and the answer is the same for a
 * candidate that does not exist, so it never tells whether one does.
 */
trait LeadsBackToCandidates
{
    protected function resolveRecord(int|string $key): Model
    {
        try {
            return parent::resolveRecord($key);
        } catch (ModelNotFoundException $exception) {
            // Only opening the page leads away; a request from a page already open keeps its refusal.
            if (Livewire::isLivewireRequest()) {
                throw $exception;
            }

            Notification::make()
                ->title('This candidate cannot be opened')
                ->body('The candidate is not in your list. They may be with another recruiter or team now, or the link may be for a different sign-in. Ask your manager if you need access.')
                ->warning()
                ->persistent()
                ->send();

            throw new HttpResponseException(redirect()->to(CandidateResource::canAccess() ? CandidateResource::getUrl() : Filament::getUrl()));
        }
    }
}
