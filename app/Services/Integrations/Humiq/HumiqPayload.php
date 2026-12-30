<?php

namespace App\Services\Integrations\Humiq;

use App\Enums\HireSeparationStatus;
use App\Enums\OfferStatus;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\Employee;
use App\Models\HireSeparation;
use App\Models\HumiqEmployeeLink;
use App\Models\HumiqHandover;
use App\Models\Offer;
use App\Models\RecruitmentRequisition;
use App\Models\User;
use App\Services\OnboardingSections;
use App\Services\Tenancy\TenantContext;
use Illuminate\Support\Carbon;

/**
 * The `data` block of a HumIQ event, as HumIQ's RMS connection contract defines it:
 *
 *   candidate {id, first_name, middle_name, last_name, date_of_birth, gender, personal_email, personal_phone},
 *   application_id, requisition_id,
 *   offer {id, status, released_at, accepted_at, expected_joining_date, ctc, variable_pay, joining_bonus, currency, salary_template},
 *   position {company, location, department, designation, grade, level, employment_type, shift, employee_category,
 *             business_unit, division, team, cost_centre, work_mode, codes {the same fields}},
 *   manager {employee_code, email},
 *   onboarding {personal, address, emergency_contact, family, education, previous_employment, statutory}   ← contract 1.3
 *   handover {reference, handed_over_at, preboarding_completed_at}   ← candidate.handed_over only (contract 1.1)
 *   documents [{id, type, file_name, url, sha256, mime_type, size_bytes, verified}]   ← added at send time (HumiqDocuments)
 *
 * References are RMS business codes (CAND-…, the application, requisition and offer codes), never
 * database ids. Organisation values are the names shown in RMS. Once HumIQ has given its lists
 * (contract 1.2, HumiqCatalogues) they come with HumIQ's own codes (`position.codes`, null where RMS does
 * not know one), the grade, level and company chosen for the hire, and `salary_template`: the code of the
 * salary structure (HumiqPlacement). Without the lists HumIQ maps the names to its own masters.
 * The personal details (date of birth, gender and `onboarding`, OnboardingSections) leave RMS with the formal hand-over
 * and with later changes to it, never before: until somebody approved it, those are null and `onboarding` is left out.
 * `offer.ctc` is the CTC of one year (OfferCompensation), which HumIQ takes as its "Annual CTC" and
 * splits with that salary structure: RMS sends no breakup. `variable_pay` is the part of it paid on
 * performance; `joining_bonus` is paid once and is not in it ("0.00": there is none).
 * The data is taken as committed in the change's own transaction.
 */
final class HumiqPayload
{
    /**
     * @param  array{reference: string, handed_over_at: string, preboarding_completed_at: string|null}|null  $handover  candidate.handed_over only
     * @return array<string, mixed>
     */
    public static function data(Offer $offer, ?CandidateJoining $joining = null, ?array $handover = null): array
    {
        /** @var CandidateApplication $application */
        $application = $offer->candidateApplication()->firstOrFail();
        /** @var Candidate $candidate */
        $candidate = $application->candidate()->withTrashed()->firstOrFail();
        /** @var RecruitmentRequisition|null $requisition */
        $requisition = $application->requisition()->with(['department', 'designation', 'location', 'reportingManager', 'hiringManager', 'workShift'])->first();
        $joining ??= CandidateJoining::query()->where('offer_id', $offer->id)->first();
        $tenant = TenantContext::current()->requireTenant();
        $releasedAt = $offer->statusHistory()->reorder()->where('to_status', OfferStatus::Released->value)->orderBy('id')->value('created_at');
        $manager = $joining !== null ? $joining->managerOnJoining() : $offer->reportingManager ?? $requisition?->reportingManager ?? $requisition?->hiringManager;
        $handedOver = $handover !== null || HumiqHandover::query()->where('candidate_application_id', $application->id)->exists();
        $details = $handedOver ? (array) $candidate->onboardingDetail()->first()?->details() : [];
        $onboarding = OnboardingSections::payload($details === [] ? [] : [...$details, ...(OnboardingSections::isFresher($candidate, $details) ? ['is_fresher' => true] : [])]);
        $joiningDate = $joining?->dateForHumiq() ?? $offer->expected_joining_date?->toDateString();
        $lists = app(HumiqCatalogues::class)->lists();
        $placement = $lists !== null ? HumiqPlacement::of($offer, $lists, $joiningDate, $joining) : null;

        return [
            'candidate' => [
                'id' => $candidate->candidate_code,
                ...self::nameParts((string) $candidate->full_name),
                'date_of_birth' => $details['personal']['date_of_birth'] ?? null,
                'gender' => $details['personal']['gender'] ?? null,
                'personal_email' => $candidate->email,
                'personal_phone' => $candidate->mobile,
            ],
            'application_id' => $application->application_code,
            'requisition_id' => $requisition?->code,
            'offer' => [
                'id' => $offer->offer_code,
                'status' => $offer->status === OfferStatus::Rejected ? 'declined' : $offer->status->value,
                'released_at' => $releasedAt !== null ? Carbon::parse($releasedAt)->toIso8601String() : null,
                'accepted_at' => $offer->accepted_at?->toIso8601String(),
                'expected_joining_date' => $joiningDate,
                'ctc' => $offer->offered_ctc !== null ? (string) $offer->offered_ctc : null,
                'variable_pay' => (string) ($offer->variable_salary ?? '0.00'),
                'joining_bonus' => (string) ($offer->joining_bonus ?? '0.00'),
                'currency' => $tenant->currency ?: 'INR',
                'salary_template' => $placement?->structure ?? $offer->humiq_structure_code,
            ],
            'position' => [
                'company' => $placement?->name('company') ?? ($tenant->legal_name ?: $tenant->name),
                'location' => $offer->location?->name ?? $requisition?->location?->name,
                'department' => $offer->offeredDepartment()?->name,
                'designation' => $offer->designation?->name ?? $requisition?->designation?->name,
                'grade' => $placement?->name('grade'),
                'level' => $placement?->name('level'),
                'employment_type' => $offer->offeredEmploymentType()?->label(),
                'shift' => ($joining !== null ? $joining->workingShift() : $offer->shift ?? $requisition?->workShift)?->name,
                ...array_map(fn (string $list): ?string => $placement?->name($list), array_combine(array_keys(HumiqLists::ON_JOINING), array_keys(HumiqLists::ON_JOINING))),
                'codes' => $placement?->positionCodes(),
            ],
            'manager' => $manager instanceof Employee ? ['employee_code' => $manager->employee_code, 'email' => $manager->email] : null,
            ...($onboarding !== [] ? ['onboarding' => $onboarding] : []),
            ...($handover !== null ? ['handover' => $handover] : []),
        ];
    }

    /**
     * The `data` of separation.raised and separation.withdrawn (contract 1.4): who the person is (RMS's references and
     * HumIQ's employee), and the separation. Nothing about the offer but its code, and none of the person's own details
     * beyond their name and contact: HumIQ has the employee already.
     *
     *   candidate {id, first_name, middle_name, last_name, personal_email, personal_phone}, application_id, requisition_id,
     *   offer {id}, employee {employee_id, employee_code},
     *   separation {reference, status (raised|withdrawn), reason, reason_label, exit_type, last_working_day, joined_on,
     *               days_served, alert, remarks, raised_by {name, email, employee_code}, raised_at,
     *               withdrawn_at, withdrawal_reason}   ← the last two on separation.withdrawn only
     *
     * @return array<string, mixed>
     */
    public static function separation(HireSeparation $separation, Offer $offer, HumiqEmployeeLink $link, User $by): array
    {
        /** @var CandidateApplication $application */
        $application = $separation->candidateApplication()->with('requisition')->firstOrFail();
        /** @var Candidate $candidate */
        $candidate = $application->candidate()->withTrashed()->firstOrFail();
        $raiser = $separation->raisedBy;
        $withdrawn = $separation->status === HireSeparationStatus::Withdrawn;

        return [
            'candidate' => [
                'id' => $candidate->candidate_code,
                ...self::nameParts((string) $candidate->full_name),
                'personal_email' => $candidate->email,
                'personal_phone' => $candidate->mobile,
            ],
            'application_id' => $application->application_code,
            'requisition_id' => $application->requisition?->code,
            'offer' => ['id' => $offer->offer_code],
            'employee' => ['employee_id' => $link->humiq_employee_id, 'employee_code' => $link->humiq_employee_code],
            'separation' => [
                'reference' => $separation->reference,
                'status' => $withdrawn ? 'withdrawn' : 'raised',
                'reason' => $separation->reason->value,
                'reason_label' => $separation->reason->label(),
                'exit_type' => $separation->reason->humiqType(),
                'last_working_day' => $separation->last_working_day->toDateString(),
                'joined_on' => $separation->joined_on->toDateString(),
                'days_served' => (int) $separation->days_served,
                'alert' => $separation->alert->value,
                'remarks' => $separation->remarks,
                'raised_by' => $raiser !== null ? ['name' => $raiser->name, 'email' => $raiser->email, 'employee_code' => $raiser->employee?->employee_code] : null,
                'raised_at' => $separation->raised_at->toIso8601String(),
                ...($withdrawn ? [
                    'withdrawn_at' => $separation->withdrawn_at?->toIso8601String(),
                    'withdrawal_reason' => $separation->withdrawal_reason,
                    'withdrawn_by' => ['name' => $by->name, 'email' => $by->email],
                ] : []),
            ],
        ];
    }

    /**
     * RMS keeps one full name: the first word is the first name, the last word the last name, and
     * anything between the middle name.
     *
     * @return array{first_name: string, middle_name: string|null, last_name: string|null}
     */
    public static function nameParts(string $fullName): array
    {
        $words = preg_split('/\s+/u', trim($fullName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $first = array_shift($words) ?? '';
        $last = array_pop($words);

        return ['first_name' => $first, 'middle_name' => $words !== [] ? implode(' ', $words) : null, 'last_name' => $last];
    }
}
