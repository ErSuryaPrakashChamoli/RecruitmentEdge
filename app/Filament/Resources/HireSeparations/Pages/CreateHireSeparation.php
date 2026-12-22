<?php

namespace App\Filament\Resources\HireSeparations\Pages;

use App\Filament\Resources\HireSeparations\Actions\RaiseSeparationAction;
use App\Filament\Resources\HireSeparations\HireSeparationResource;
use App\Models\CandidateJoining;
use App\Models\User;
use App\Services\HireSeparationService;
use DomainException;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class CreateHireSeparation extends CreateRecord
{
    protected static string $resource = HireSeparationResource::class;

    protected static ?string $title = 'Raise separation';

    protected static bool $canCreateAnother = false;

    /**
     * Raised through HireSeparationService, which checks the permission, the hire's visibility, the dates and that no
     * separation stands yet (the option list is only a convenience).
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $joining = CandidateJoining::query()->find($data['candidate_joining_id'] ?? null);
        $user = auth()->user();
        abort_unless($joining !== null && $user instanceof User, 403);

        try {
            return app(HireSeparationService::class)->raise($joining, $user, $data);
        } catch (DomainException $e) {
            Notification::make()->title('The separation could not be raised')->body($e->getMessage())->danger()->persistent()->send();

            throw new Halt;
        }
    }

    protected function getCreatedNotification(): ?Notification
    {
        RaiseSeparationAction::raised($this->record);

        return null;
    }

    protected function getRedirectUrl(): string
    {
        return HireSeparationResource::getUrl('view', ['record' => $this->record]);
    }
}
