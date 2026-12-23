<?php

/*
| RMS → HumIQ HRMS integration (HumIQ's Integration Hub). Each tenant configures its own connection
| (base URL, system code, API key, signing secret, webhook secret) in Administration → HumIQ; nothing
| here is a credential or a tenant's URL. RMS never connects to HumIQ's database.
*/
return [

    // HumIQ's events endpoint, added to each tenant's HumIQ URL; {system_code} becomes the tenant's
    // integration code. If HumIQ moves its API, change only this (or HUMIQ_EVENTS_PATH).
    'events_path' => env('HUMIQ_EVENTS_PATH', '/api/v1/integrations/{system_code}/events'),

    // Contract 1.1 §7: where a hand-over stands in HumIQ (same API key); {application} becomes RMS's
    // application code.
    'handovers_path' => env('HUMIQ_HANDOVERS_PATH', '/api/v1/integrations/{system_code}/handovers/{application}'),

    // Contract 1.2 §7a: the companies, grades, salary structures and other records RMS may choose for a hire.
    'masters_path' => env('HUMIQ_MASTERS_PATH', '/api/v1/integrations/{system_code}/masters'),

    'lists' => [
        // HumIQ's lists are read again this often (integrations:sweep), and this long after a failed read.
        'every_hours' => 6,
        'retry_minutes' => 60,
        // The hand-over window reads them again first when they are older than this.
        'hand_over_minutes' => 10,
    ],

    'reconcile' => [
        // Each open hand-over is read back from HumIQ this often (integrations:sweep queues the due ones),
        // and at once after an acknowledgement RMS could not apply.
        'every_hours' => 24,
        // After a failed read (HumIQ unreachable, or an answer RMS cannot use) the next try waits this long.
        'retry_minutes' => 60,
        // A hand-over sent again for a joiner HumIQ already has is read back this many seconds after it is delivered.
        'after_resend_seconds' => 30,
        // Bytes of HumIQ's status answer read (it lists the hand-over's documents).
        'response_bytes' => 65536,
    ],

    'delivery' => [
        // Attempts per event before it is marked failed (network errors, 429 and 5xx are retried).
        'max_attempts' => (int) env('HUMIQ_MAX_ATTEMPTS', 10),
        // Retry n waits min(cap, 2^(n-1)) minutes: 1, 2, 4, 8 … capped.
        'backoff_cap_minutes' => 60,
        'connect_timeout_seconds' => 5,
        'timeout_seconds' => 20,
        // Bytes of HumIQ's answer read (enough for its JSON error or receipt).
        'response_bytes' => 4096,
        // Events claimed and not finished within this many seconds are recovered by integrations:sweep.
        'claim_seconds' => 120,
    ],

    'documents' => [
        // Signed document links expire after this many hours (never more than 24).
        'link_hours' => (int) env('HUMIQ_DOCUMENT_LINK_HOURS', 24),
        // Candidate document types handed over with an offer (DocumentType values); the offer letter,
        // the résumé and the photo on the latest information form (type `photo`) are always included.
        // Salary slips and bank details are never handed over, even if listed
        // (HumiqDocuments::NEVER_HANDED_OVER); "other" is left out because an unclassified upload may
        // be either.
        'types' => ['id_proof', 'photo_id', 'address_proof', 'education_certificate', 'experience_letter', 'relieving_letter'],
    ],

    'webhooks' => [
        // X-HumIQ-Timestamp must be within this many seconds of now.
        'tolerance_seconds' => 300,
        // After the webhook secret is changed here, the previous one keeps verifying for this many hours.
        'rotation_overlap_hours' => 24,
    ],

    // Delivered events keep their (encrypted) payload this many days, then only the metadata stays.
    'payload_retention_days' => (int) env('HUMIQ_PAYLOAD_RETENTION_DAYS', 30),

    // HumIQ on the same private network as RMS, where its name resolves to an internal address: the exact host
    // names, separated by commas (hr.example.com). Set by whoever runs the server, never by a tenant. Holds in
    // production too; https with a valid certificate is still needed, and only HumIQ calls may use it.
    'private_hosts' => array_values(array_filter(array_map('trim', explode(',', strtolower((string) env('HUMIQ_PRIVATE_HOSTS', '')))))),

    // Local rehearsals only: allow an http:// or private-network HumIQ URL (e.g. http://127.0.0.1:8000).
    // Ignored when APP_ENV is production — there every URL passes the SSRF guard (https, public addresses or private_hosts).
    'allow_private_network' => (bool) env('HUMIQ_ALLOW_PRIVATE_NETWORK', false),
];
