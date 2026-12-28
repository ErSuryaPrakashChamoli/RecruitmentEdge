<?php

namespace App\Enums;

/**
 * What comes next between an accepted offer and a finished onboarding (App\Services\JoiningSteps).
 */
enum JoiningStep: string
{
    case AddRecord = 'add_record';
    case SendLink = 'send_link';
    case Confirm = 'confirm';
    case AskAssets = 'ask_assets';
    case Collect = 'collect';
    case Verify = 'verify';
    case WaitForAssets = 'wait_for_assets';
    case Join = 'join';
    case HandOver = 'hand_over';
    case CompleteDocuments = 'complete_documents';
    case CompleteOnboarding = 'complete_onboarding';
    case Closed = 'closed';

    public function heading(): string
    {
        return match ($this) {
            self::AddRecord => 'Add the joining record',
            self::SendLink => 'Send the preboarding link',
            self::Confirm => 'Confirm the joining',
            self::AskAssets => 'Ask the asset team for the assets',
            self::Collect => 'Collect the details and documents',
            self::Verify => 'Verify the documents and the details',
            self::WaitForAssets => 'Wait for the asset team',
            self::Join => 'Mark the candidate as joined',
            self::HandOver => 'Hand over to HumIQ',
            self::CompleteDocuments => 'Mark the documents as completed',
            self::CompleteOnboarding => 'Mark the onboarding as completed',
            self::Closed => 'The joining is closed',
        };
    }

    /**
     * The step once it is behind the person, for the list of steps on the joining.
     */
    public function done(): string
    {
        return match ($this) {
            self::AddRecord => 'Joining record',
            self::SendLink => 'Preboarding link sent',
            self::Confirm => 'Joining confirmed',
            self::AskAssets => 'Assets asked for',
            self::Collect => 'Details and documents in',
            self::Verify => 'Verified',
            self::WaitForAssets => 'Assets ready',
            self::Join => 'Joined',
            self::HandOver => 'Handed over to HumIQ',
            self::CompleteDocuments => 'Documents completed',
            self::CompleteOnboarding => 'Onboarding completed',
            self::Closed => 'Closed',
        };
    }

    /**
     * What the stage dialog says it waits for.
     */
    public function waitsFor(): string
    {
        return match ($this) {
            self::AddRecord => 'the joining record is there',
            self::SendLink => 'the preboarding link is sent',
            self::Confirm => 'the joining is confirmed',
            self::AskAssets => 'the asset team is asked for the assets',
            self::Collect => 'the details and documents are in',
            self::Verify => 'the documents and details are verified',
            self::WaitForAssets => 'the asset team has the assets ready',
            self::Join => 'the candidate is marked as joined',
            self::HandOver => 'the candidate is handed over to HumIQ',
            self::CompleteDocuments => 'the documents are marked as completed',
            self::CompleteOnboarding => 'the onboarding is marked as completed',
            self::Closed => 'the joining is open again',
        };
    }
}
