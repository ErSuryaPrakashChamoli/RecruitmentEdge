<?php

namespace App\Services\Website;

use App\Enums\WebsiteEnquiryStatus;
use App\Enums\WebsitePermission;
use App\Mail\WebsiteEnquiryMail;
use App\Models\User;
use App\Models\WebsiteEnquiry;
use App\Services\Export\ReportExportService;
use App\Services\NameCase;
use App\Services\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * "Talk to sales" submissions from the public website (Website → Enquiries). Visitors are anonymous: the route is
 * rate-limited (the 'website-enquiry' limiter), a hidden field catches simple bots and the visitor's address is kept
 * only as a keyed hash. Nobody is e-mailed unless WEBSITE_ENQUIRY_NOTIFY_EMAIL names an address. People with the
 * Enquiries permission (and platform operators with platform.website.leads) work the list; every change is audited.
 */
final class WebsiteEnquiryService
{
    public const array TEAM_SIZES = ['1-50' => '1–50', '51-200' => '51–200', '201-500' => '201–500', '501-1000' => '501–1,000', '1000+' => 'More than 1,000'];

    /**
     * Where a lead came from, as the contact form's hidden field sends it (site.js): only these keys are kept.
     */
    public const array ATTRIBUTION = [
        'utm_source' => 'Source', 'utm_medium' => 'Medium', 'utm_campaign' => 'Campaign', 'utm_term' => 'Term', 'utm_content' => 'Content',
        'gclid' => 'Google Ads click', 'fbclid' => 'Meta click', 'msclkid' => 'Microsoft Ads click', 'li_fat_id' => 'LinkedIn click',
        'referrer' => 'Came from', 'landing' => 'First page', 'first_seen' => 'First visit',
    ];

    /**
     * @param  array<string, mixed>  $data  validated input
     */
    public function submit(array $data, ?string $ip, ?string $path): WebsiteEnquiry
    {
        $enquiry = TenantContext::current()->runWithoutTenant(fn (): WebsiteEnquiry => WebsiteEnquiry::query()->create([
            'name' => mb_substr((string) NameCase::person((string) $data['name']), 0, 120),
            'email' => mb_strtolower(trim((string) $data['email'])),
            'company' => self::text($data['company'] ?? null, 160),
            'job_title' => self::text($data['job_title'] ?? null, 120),
            'phone' => self::text($data['phone'] ?? null, 40),
            'team_size' => array_key_exists((string) ($data['team_size'] ?? ''), self::TEAM_SIZES) ? (string) $data['team_size'] : null,
            'interest' => self::text($data['interest'] ?? null, 64),
            'message' => self::text($data['message'] ?? null, 2000),
            'source_path' => $path !== null ? mb_substr($path, 0, 190) : null,
            'attribution' => is_array($data['attribution'] ?? null) && $data['attribution'] !== [] ? $data['attribution'] : null,
            'status' => WebsiteEnquiryStatus::New,
            'ip_hash' => $ip !== null ? hash_hmac('sha256', $ip, (string) config('app.key')) : null,
        ]));

        $notify = trim((string) config('website.enquiries.notify'));

        if ($notify !== '' && filter_var($notify, FILTER_VALIDATE_EMAIL) !== false) {
            TenantContext::current()->runWithoutTenant(fn () => Mail::to($notify)->queue((new WebsiteEnquiryMail((int) $enquiry->id))->afterCommit()));
        }

        return $enquiry;
    }

    /**
     * The attribution JSON from the form, reduced to known keys and short plain values.
     *
     * @return array<string, string>
     */
    public static function attribution(?string $json): array
    {
        $data = json_decode((string) $json, true);

        if (! is_array($data)) {
            return [];
        }

        $kept = [];

        foreach (array_keys(self::ATTRIBUTION) as $key) {
            $value = $data[$key] ?? null;

            if (is_string($value) && ($value = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '')) !== '') {
                $kept[$key] = mb_substr($value, 0, in_array($key, ['referrer', 'landing'], true) ? 300 : 150);
            }
        }

        return $kept;
    }

    /**
     * One line for the editor: "google / cpc · spring-hiring".
     *
     * @param  array<string, string>|null  $attribution
     */
    public static function attributionSummary(?array $attribution): ?string
    {
        if (empty($attribution)) {
            return null;
        }

        $source = trim(($attribution['utm_source'] ?? '').(isset($attribution['utm_medium']) ? ' / '.$attribution['utm_medium'] : ''), ' /');

        if ($source === '') {
            $source = match (true) {
                isset($attribution['gclid']) => 'Google Ads',
                isset($attribution['fbclid']) => 'Meta ads',
                isset($attribution['msclkid']) => 'Microsoft Ads',
                isset($attribution['li_fat_id']) => 'LinkedIn ads',
                isset($attribution['referrer']) => (string) (parse_url((string) $attribution['referrer'], PHP_URL_HOST) ?: 'Referral'),
                default => 'Direct',
            };
        }

        return $source.(isset($attribution['utm_campaign']) ? ' · '.$attribution['utm_campaign'] : '');
    }

    /**
     * @return Collection<int, WebsiteEnquiry>
     */
    public function list(?WebsiteEnquiryStatus $status = null, int $limit = 100): Collection
    {
        return WebsiteEnquiry::query()->with('handler')
            ->when($status !== null, fn ($query) => $query->where('status', $status->value))
            ->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get();
    }

    public function newCount(): int
    {
        return WebsiteEnquiry::query()->where('status', WebsiteEnquiryStatus::New->value)->count();
    }

    public function setStatus(WebsiteEnquiry $enquiry, WebsiteEnquiryStatus $status, User $actor, ?string $note = null): void
    {
        WebsiteAccess::authorize($actor, WebsitePermission::Leads);
        $before = $enquiry->status;
        $enquiry->forceFill(['status' => $status, 'handled_by' => $actor->id, 'handled_at' => now()])->save();
        WebsiteAudit::record($actor, $enquiry, 'website_enquiry_status_changed', ['status' => $before?->value], ['status' => $status->value], $note);
    }

    /**
     * Erase one enquiry for good (e.g. the person asked for their details to be deleted). The audit keeps the enquiry's
     * number and the reason only, never the person's details.
     */
    public function erase(WebsiteEnquiry $enquiry, string $reason, User $actor): void
    {
        WebsiteAccess::authorize($actor, WebsitePermission::Leads);
        WebsiteAudit::record($actor, $enquiry, 'website_enquiry_erased', null, ['enquiry_id' => $enquiry->id], mb_substr(trim($reason), 0, 300));
        $enquiry->delete();
    }

    /**
     * The enquiries as CSV rows for a spreadsheet or CRM (text cells guarded against formulas).
     *
     * @return array{headers: list<string>, rows: list<list<mixed>>}
     */
    public function export(?WebsiteEnquiryStatus $status, User $actor): array
    {
        WebsiteAccess::authorize($actor, WebsitePermission::Leads);
        $enquiries = WebsiteEnquiry::query()->when($status !== null, fn ($query) => $query->where('status', $status->value))->orderByDesc('created_at')->get();
        $rows = $enquiries->map(fn (WebsiteEnquiry $enquiry): array => array_map(ReportExportService::neutraliseFormula(...), [
            $enquiry->created_at?->format('Y-m-d H:i'), $enquiry->status?->label(), $enquiry->name, $enquiry->email, $enquiry->company, $enquiry->job_title, $enquiry->phone,
            self::TEAM_SIZES[$enquiry->team_size] ?? $enquiry->team_size, $enquiry->interest, $enquiry->message, $enquiry->source_path,
            ...array_map(fn (string $key): ?string => $enquiry->attribution[$key] ?? null, array_keys(self::ATTRIBUTION)),
        ]))->values()->all();

        WebsiteAudit::record($actor, $actor, 'website_enquiries_exported', null, ['status' => $status?->value ?? 'all', 'rows' => count($rows)]);

        return [
            'headers' => ['Received', 'Status', 'Name', 'E-mail', 'Company', 'Job title', 'Phone', 'Team size', 'Interest', 'Message', 'Sent from page', ...array_values(self::ATTRIBUTION)],
            'rows' => $rows,
        ];
    }

    private static function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
