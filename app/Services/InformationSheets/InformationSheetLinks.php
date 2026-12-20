<?php

namespace App\Services\InformationSheets;

use App\Enums\CommunicationChannel;
use App\Enums\EmployeeStatus;
use App\Enums\TimelineEventType;
use App\Enums\TimelineSource;
use App\Jobs\SendInformationSheetSmsJob;
use App\Mail\CandidateInformationSheetLink;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateInformationSheet;
use App\Models\Employee;
use App\Services\Branding;
use App\Services\CandidateTimelineService;
use App\Services\Communication\CommunicationPreferenceService;
use App\Services\Communication\CommunicationProviderManager;
use App\Services\Communication\OutboundGuard;
use App\Services\PhoneNumber;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * The links to the information sheet. Every recruiter has one of their own, to share with anyone: what is filled in
 * through it reaches that recruiter. Sent to one person, the same link also carries that sheet's key (?k=), which fills
 * in what the recruiter already knows and ties the answer to the request. It works for 24 hours (owner, 2026-12-20) and
 * until the form is in; after that only the recruiter opens it again, by sending it once more or asking for changes. The
 * key is derived from the sheet, so that is the same link, and what the candidate had begun on their phone is still there.
 */
class InformationSheetLinks
{
    public const int VALID_HOURS = 24;

    private const int CODE_LENGTH = 8;

    /** Letters and digits nobody confuses when typing a link off a screen. */
    private const string CODE_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    public function __construct(
        private readonly CommunicationProviderManager $providers,
        private readonly CommunicationPreferenceService $preferences,
        private readonly OutboundGuard $guard,
        private readonly CandidateTimelineService $timeline,
    ) {}

    /**
     * The recruiter's own link, made the first time it is asked for.
     */
    public function forRecruiter(Employee $recruiter): string
    {
        return route('portal.form.show', ['code' => $this->code($recruiter)]);
    }

    /**
     * The link for the person this sheet was sent to.
     */
    public function forSheet(CandidateInformationSheet $sheet): string
    {
        return route('portal.form.show', ['code' => $this->code($sheet->recruiter), 'k' => self::key($sheet)]);
    }

    /**
     * Whose link it is. Null once the recruiter no longer works here.
     */
    public function recruiter(string $code): ?Employee
    {
        return Employee::query()->where('form_code', $code)->where('status', EmployeeStatus::Active)->first();
    }

    /**
     * The sheet a link's key belongs to, whatever state it is in.
     */
    public function sheet(Employee $recruiter, ?string $key): ?CandidateInformationSheet
    {
        if ($key === null || preg_match('/^([0-9a-z]{26})[0-9a-f]{24}$/', $key, $parts) !== 1) {
            return null;
        }

        $sheet = CandidateInformationSheet::query()->where('public_id', $parts[1])->where('recruiter_id', $recruiter->id)->whereNotNull('sent_at')->first();

        return $sheet !== null && hash_equals(self::key($sheet), $key) ? $sheet : null;
    }

    /**
     * Sends the form to somebody by email, text message or both, and remembers that it was asked for. Without a channel
     * only the link is made, for the recruiter to pass on.
     *
     * @param  array{full_name: string, mobile?: ?string, email?: ?string, requisition_id?: ?int, source_id?: ?int}  $person
     * @param  list<CommunicationChannel>  $channels
     *
     * @throws DomainException when a channel cannot reach them
     */
    public function send(Employee $recruiter, array $person, array $channels, ?Candidate $candidate = null): CandidateInformationSheet
    {
        $sheet = new CandidateInformationSheet([
            'recruiter_id' => $recruiter->id,
            'candidate_id' => $candidate?->id,
            'full_name' => $person['full_name'],
            'mobile' => $person['mobile'] ?? null,
            'email' => $person['email'] ?? null,
            'requisition_id' => $person['requisition_id'] ?? null,
            'source_id' => $person['source_id'] ?? null,
        ]);
        $sheet->setRelation('recruiter', $recruiter);

        return $this->deliver($sheet, $channels);
    }

    /**
     * Sends the same link again and gives it its full time.
     *
     * @param  list<CommunicationChannel>  $channels
     */
    public function sendAgain(CandidateInformationSheet $sheet, array $channels): CandidateInformationSheet
    {
        if (! $sheet->isOpen()) {
            throw new DomainException('The candidate has already filled in this form.');
        }

        return $this->deliver($sheet, $channels);
    }

    /**
     * Sends a filled-in form back: the link opens once more, for the parts that have to change only. What the candidate
     * sent stays readable until the changes are in. Asked again, the new list and note replace the earlier ones.
     *
     * @param  list<string>  $parts  InformationSheetFields::parts()
     * @param  list<CommunicationChannel>  $channels
     *
     * @throws DomainException when there is nothing to change, or a channel cannot reach them
     */
    public function askForChanges(CandidateInformationSheet $sheet, array $parts, ?string $note, array $channels): CandidateInformationSheet
    {
        if ($sheet->submitted_at === null) {
            throw new DomainException('The candidate has not filled in this form yet. Send it again instead.');
        }

        $parts = array_values(array_intersect(array_keys(InformationSheetFields::parts()), $parts));

        if ($parts === []) {
            throw new DomainException('Choose what the candidate has to change.');
        }

        return $this->deliver($sheet->fill(['changes_requested' => $parts, 'changes_note' => filled($note) ? trim($note) : null, 'changes_requested_at' => now()]), $channels);
    }

    /**
     * The form is good as it is after all: the link closes again.
     */
    public function withdrawChanges(CandidateInformationSheet $sheet): void
    {
        if ($sheet->submitted_at === null || $sheet->changes_requested_at === null) {
            throw new DomainException('No changes are being waited for.');
        }

        $sheet->update(['changes_requested' => null, 'changes_note' => null, 'changes_requested_at' => null]);
        AuditLog::record($sheet, 'information_sheet_changes_withdrawn', null, null);
    }

    /**
     * Whether text messages can be sent from here at all.
     */
    public function canText(): bool
    {
        return $this->providers->for(CommunicationChannel::Sms)?->isConfigured() ?? false;
    }

    /**
     * The words that go with the recruiter's own link.
     */
    public function message(Employee $recruiter): string
    {
        return 'Hello, please fill in your information form for '.Branding::tenantName().': '.$this->forRecruiter($recruiter);
    }

    /**
     * The words that go with the link sent to one person, the same by text message and WhatsApp.
     */
    public function messageFor(CandidateInformationSheet $sheet): string
    {
        $ask = $sheet->changes_requested_at === null
            ? 'please fill in your information form for '.Branding::tenantName().'.'
            : 'please change this in your information form for '.Branding::tenantName().': '.InformationSheetFields::partNames($sheet->changes_requested).'.';

        return "Hello {$sheet->full_name}, {$ask} The link works for ".self::VALID_HOURS." hours: {$this->forSheet($sheet)}";
    }

    /**
     * Opens WhatsApp on the recruiter's own phone or computer with the message ready to send.
     */
    public function whatsAppUrl(string $message, ?string $mobile = null): string
    {
        return 'https://wa.me/'.ltrim((string) PhoneNumber::international($mobile), '+').'?text='.rawurlencode($message);
    }

    /**
     * @param  list<CommunicationChannel>  $channels
     */
    private function deliver(CandidateInformationSheet $sheet, array $channels): CandidateInformationSheet
    {
        if ($sheet->recruiter?->status !== EmployeeStatus::Active) {
            throw new DomainException('The recruiter of this form has left, so its link no longer works. Send the candidate a new form instead.');
        }

        foreach ($channels as $channel) {
            if (($problem = $this->cannotReach($sheet, $channel)) !== null) {
                throw new DomainException($problem);
            }
        }

        $again = $sheet->exists;
        $changes = $sheet->changes_requested_at === null ? null : InformationSheetFields::partNames($sheet->changes_requested);
        [$event, $title] = match (true) {
            $changes !== null => ['information_sheet_changes_asked', "Asked to change the information form: {$changes}"],
            $again => ['information_sheet_sent_again', 'Asked again to fill in the information form'],
            default => ['information_sheet_sent', 'Asked to fill in the information form'],
        };

        DB::transaction(function () use ($sheet, $channels, $changes, $event, $title): void {
            $sheet->fill(['sent_at' => now(), 'expires_at' => now()->addHours(self::VALID_HOURS)])->save();
            AuditLog::record($sheet, $event, null, [
                'recruiter_id' => $sheet->recruiter_id,
                'channels' => array_map(fn (CommunicationChannel $channel): string => $channel->value, $channels),
                ...($changes === null ? [] : ['changes' => $sheet->changes_requested]),
            ]);

            if ($sheet->candidate_id !== null) {
                $this->timeline->record($sheet->candidate_id, TimelineEventType::RecruiterAction, $title,
                    source: TimelineSource::Recruiter, actor: $sheet->recruiter, related: ['subject' => $sheet]);
            }
        });

        if (in_array(CommunicationChannel::Email, $channels, true)) {
            Mail::to($sheet->email)->send(new CandidateInformationSheetLink((string) $sheet->full_name, $this->forSheet($sheet), $sheet->recruiter->fullName(), $changes, $sheet->changes_note));
        }

        if (in_array(CommunicationChannel::Sms, $channels, true)) {
            SendInformationSheetSmsJob::dispatch($sheet->id);
        }

        return $sheet;
    }

    private function cannotReach(CandidateInformationSheet $sheet, CommunicationChannel $channel): ?string
    {
        $address = $channel === CommunicationChannel::Email ? $sheet->email : PhoneNumber::international($sheet->mobile);

        return match (true) {
            blank($address) => "Enter the candidate's ".($channel === CommunicationChannel::Email ? 'email address' : 'mobile number').' first.',
            $channel === CommunicationChannel::Sms && ! $this->canText() => 'Text messages are not set up yet. Send it by email, or share the link on WhatsApp.',
            $channel === CommunicationChannel::Sms && $this->guard->active() && ! $this->guard->allowsPhone($address) => 'This is a test system: it may not text that number.',
            $sheet->candidate_id !== null => $this->preferences->blockedReason($sheet->candidate, $channel),
            default => null,
        };
    }

    private function code(Employee $recruiter): string
    {
        if ($recruiter->form_code === null) {
            do {
                $code = collect(range(1, self::CODE_LENGTH))->map(fn (): string => self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)])->implode('');
            } while (Employee::query()->withTrashed()->where('form_code', $code)->exists());

            // Two first uses at once: the one that was saved first is the link.
            Employee::query()->withTrashed()->whereKey($recruiter->id)->whereNull('form_code')->update(['form_code' => $code]);
            $recruiter->setRawAttributes([...$recruiter->getAttributes(), 'form_code' => Employee::query()->withTrashed()->whereKey($recruiter->id)->value('form_code')], sync: true);
        }

        return $recruiter->form_code;
    }

    private static function key(CandidateInformationSheet $sheet): string
    {
        $id = strtolower($sheet->public_id);

        return $id.substr(hash_hmac('sha256', "information-sheet|{$id}", (string) config('app.key')), 0, 24);
    }
}
