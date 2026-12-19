<?php

/*
 * The public website and its CMS (App\Services\Website). Everything a visitor sees is edited in the CMS (Platform →
 * Website, or the Website studio at /studio); these are the server-level switches only.
 */
return [

    /*
     * A server-wide kill switch for search engines: false keeps every page "noindex" and robots.txt closed, whatever
     * the editors chose in Website → Search engines. Set WEBSITE_INDEXING=false on staging and demo servers.
     */
    'indexing' => (bool) env('WEBSITE_INDEXING', true),

    'enquiries' => [
        /*
         * Where a new "talk to sales" enquiry is e-mailed (empty: nobody is e-mailed; enquiries wait in Website →
         * Enquiries). Queued on `notifications`, carrying the enquiry id only.
         */
        'notify' => env('WEBSITE_ENQUIRY_NOTIFY_EMAIL'),

        // The contact form's limits per visitor address (the 'website-enquiry' rate limiter).
        'per_minute' => (int) env('WEBSITE_ENQUIRY_PER_MINUTE', 5),
        'per_day' => (int) env('WEBSITE_ENQUIRY_PER_DAY', 30),
    ],

    'team' => [
        /*
         * How long a website team invitation (or a studio "forgot password" link) works, in hours. Used by the
         * `website_team` password broker (config/auth.php).
         */
        'invitation_hours' => (int) env('WEBSITE_TEAM_INVITATION_HOURS', 72),
    ],
];
