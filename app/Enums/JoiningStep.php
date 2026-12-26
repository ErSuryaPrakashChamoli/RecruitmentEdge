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
    case Collect = 'collect';
    case Verify = 'verify';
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
            self::Collect => 'Collect the details and documents',
            self::Verify => 'Verify the documents and the details',
            self::Join => 'Mark the candidate as joined',
            self::HandOver => 'Hand over to HumIQ',
            self::CompleteDocuments => 'Mark the documents as completed',
            self::CompleteOnboarding => 'Mark the onboarding as completed',
            self::Closed => 'The joining is closed',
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
            self::Collect => 'the details and documents are in',
            self::Verify => 'the documents and details are verified',
            self::Join => 'the candidate is marked as joined',
            self::HandOver => 'the candidate is handed over to HumIQ',
            self::CompleteDocuments => 'the documents are marked as completed',
            self::CompleteOnboarding => 'the onboarding is marked as completed',
            self::Closed => 'the joining is open again',
        };
    }
}
