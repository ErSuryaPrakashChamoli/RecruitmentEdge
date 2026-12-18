<?php

namespace App\Enums;

use App\Models\AutomationRule;
use App\Models\CandidateSource;
use App\Models\CommunicationTemplate;
use App\Models\Interviewer;
use App\Models\JobPosting;
use App\Models\OfferLetterTemplate;
use App\Models\RecruitmentPipelineTemplate;
use App\Models\RecruitmentRejectionReason;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * The kinds of ready-made template in the Template Library, in the order a hiring team meets them:
 * advertise a position, record where candidates come from, move them through stages, write to them,
 * close them with a reason, make an offer — then automate and bring data in.
 */
enum TemplateLibraryCategory: string
{
    case JobDescriptions = 'job_descriptions';
    case CandidateSources = 'candidate_sources';
    case Pipelines = 'pipelines';
    case Messages = 'messages';
    case RejectionReasons = 'rejection_reasons';
    case OfferLetters = 'offer_letters';
    case Automation = 'automation';
    case ImportFiles = 'import_files';

    public function label(): string
    {
        return match ($this) {
            self::JobDescriptions => 'Job descriptions',
            self::CandidateSources => 'Candidate sources',
            self::Pipelines => 'Hiring pipelines',
            self::Messages => 'Candidate messages',
            self::RejectionReasons => 'Rejection reasons',
            self::OfferLetters => 'Offer letters',
            self::Automation => 'Automation',
            self::ImportFiles => 'Import files',
        };
    }

    /**
     * One plain line on how the templates of this kind are used once they are in the workspace.
     */
    public function howToUse(): string
    {
        return match ($this) {
            self::JobDescriptions => 'Pick the role, choose the open position it is for, and a draft advert is created. Adjust it, then publish it to your careers page.',
            self::CandidateSources => 'Sources are chosen when you add a candidate, so reports can show which channel brings the people you hire.',
            self::Pipelines => 'A pipeline is the list of stages a candidate passes through, one stage at a time and in order. Choose it when you raise a requisition.',
            self::Messages => 'Messages are added as drafts, so nothing is sent by surprise. Read the wording, then set the message to Active. WhatsApp and SMS also need your provider connected.',
            self::RejectionReasons => 'Recruiters must pick a reason when they reject a candidate or a candidate drops out. Clear reasons make it easy to see why you lose people.',
            self::OfferLetters => 'Choose a letter when you prepare an offer. The name, designation, salary and dates are filled in from the offer itself.',
            self::Automation => 'Automation rules chase feedback, offers and joining dates for you. Each recipe starts as a draft rule that you test before switching on.',
            self::ImportFiles => 'Download the blank file, fill one row per person without changing the headings, then upload it on the screen named on the card.',
        };
    }

    /**
     * The record a template of this kind becomes. Its own policy decides who may add one.
     *
     * @return class-string<Model>
     */
    public function model(): string
    {
        return match ($this) {
            self::JobDescriptions => JobPosting::class,
            self::CandidateSources => CandidateSource::class,
            self::Pipelines => RecruitmentPipelineTemplate::class,
            self::Messages => CommunicationTemplate::class,
            self::RejectionReasons => RecruitmentRejectionReason::class,
            self::OfferLetters => OfferLetterTemplate::class,
            self::Automation => AutomationRule::class,
            self::ImportFiles => Interviewer::class,
        };
    }

    public function canBeUsedBy(User $user): bool
    {
        return $user->can('create', $this->model());
    }

    /**
     * Whether a template is copied into the workspace with one click. A job description needs a
     * position, automation has its own screen, and an import file is downloaded.
     */
    public function isInstallable(): bool
    {
        return ! in_array($this, [self::JobDescriptions, self::Automation, self::ImportFiles], true);
    }
}
