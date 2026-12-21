<?php

namespace App\Services\TemplateLibrary;

use App\Services\ClientRegion;

/**
 * Job descriptions of the Template Library: public advert text for the roles teams hire most.
 * They say nothing about the company, pay, location or experience; the careers page shows the last
 * three from the requisition itself.
 */
class JobDescriptionContent
{
    /**
     * @return array<int, array{key: string, name: string, use_when: string, summary: string, description: string}>
     */
    public function all(): array
    {
        [$taxFilings, $accountingSoftware] = ClientRegion::isIndia() ? ['GST and TDS filings', 'accounting software such as Tally'] : ['tax filings', 'accounting software'];

        return [
            $this->role(
                'sales_executive', 'Sales Executive', 'Use it for field or inside sales roles with a monthly target.',
                'Meet customers, understand what they need and close sales that last.',
                'You will be the face of the company for our customers. You will find new business, build trust and meet a clear monthly target with the support of your manager.',
                ['Find and qualify new customers through calls, visits and referrals', 'Explain our products clearly and prepare quotations', 'Follow up on time and close orders', 'Keep customer records and the sales pipeline up to date', 'Share market feedback with the team'],
                ['Clear spoken communication in English and the local language', 'Comfort with targets and regular travel within the area', 'Basic Excel or CRM skills', 'An honest, patient way of working with customers'],
                'Experience selling in the same industry.',
            ),
            $this->role(
                'customer_support', 'Customer Support Associate', 'Use it for voice, chat or email support and for BPO hiring.',
                'Help customers by phone, chat and email, and solve their problem the first time.',
                'You will answer customer questions, solve problems and make sure each person leaves the conversation knowing what happens next.',
                ['Answer calls, chats and emails politely and within the agreed time', 'Understand the problem and give a correct solution', 'Record every conversation in the system', 'Pass complex cases to the right team and follow up until they are closed', 'Meet quality and attendance standards'],
                ['Good listening skills and clear speech', 'Typing and basic computer skills', 'A calm manner with upset customers', 'Willingness to work in shifts, where the role needs it'],
                'Earlier experience in a contact centre or customer-facing role.',
            ),
            $this->role(
                'software_engineer', 'Software Engineer', 'Use it for developers. Add your own technology stack before publishing.',
                'Build, test and improve software that people use every day.',
                'You will design, build and maintain features with a small team, from the first discussion to the day they are in use.',
                ['Turn requirements into clean, tested code', 'Review the work of teammates and welcome review of your own', 'Find and fix problems in existing features', 'Write short, useful technical notes', 'Take part in planning and suggest simpler ways to do things'],
                ['Solid programming skills in at least one modern language', 'Understanding of databases, APIs and version control', 'Experience of writing automated tests', 'Clear written and spoken communication'],
                'Experience with cloud hosting and automated deployment.',
            ),
            $this->role(
                'hr_recruiter', 'HR Recruiter', 'Use it when you are growing your own hiring team.',
                'Find the right people and give every candidate a good experience.',
                'You will manage hiring from the approved requisition to the day the person joins, working closely with hiring managers.',
                ['Understand each position with the hiring manager', 'Source candidates from job portals, referrals and your network', 'Screen profiles, schedule interviews and collect feedback on time', 'Manage offers and stay in touch until the candidate joins', 'Keep every record accurate and up to date'],
                ['Good communication and follow-up habits', 'Experience of sourcing on job portals', 'Ability to manage several positions at once', 'Respect for the privacy of candidates'],
                'Experience of hiring for volume or specialist roles.',
            ),
            $this->role(
                'accounts_executive', 'Accounts Executive', 'Use it for day-to-day accounting, billing and tax filing support.',
                'Keep our books accurate, our payments on time and our filings in order.',
                'You will look after daily accounting work and support the finance manager with month-end closing and statutory filings.',
                ['Record purchases, sales, receipts and payments', 'Prepare invoices and follow up on collections', 'Reconcile bank and vendor accounts', 'Prepare data for '.$taxFilings, 'Support audits with complete, organised records'],
                ['A degree in commerce or a related field', 'Working knowledge of '.$accountingSoftware, 'Good Excel skills', 'Care with numbers and with confidential information'],
                'Experience of month-end closing.',
            ),
            $this->role(
                'store_operations', 'Store Operations Associate', 'Use it for retail stores, warehouses and dark stores.',
                'Help the store run smoothly, from stock to billing to a happy customer.',
                'You will keep the store clean, stocked and welcoming, and help customers find what they need.',
                ['Receive, count and arrange stock', 'Help customers and handle billing', 'Check prices, labels and expiry dates', 'Report damage or shortage the same day', 'Follow safety and hygiene rules'],
                ['Willingness to stand, move stock and work in shifts', 'Basic reading, writing and arithmetic', 'A polite, helpful manner', 'Good attendance'],
                'Earlier experience in retail or a warehouse.',
            ),
        ];
    }

    /**
     * @param  array<int, string>  $duties
     * @param  array<int, string>  $requirements
     * @return array{key: string, name: string, use_when: string, summary: string, description: string}
     */
    private function role(string $key, string $name, string $useWhen, string $summary, string $about, array $duties, array $requirements, string $goodToHave): array
    {
        $list = fn (array $lines): string => implode("\n", array_map(fn (string $line): string => "• {$line}", $lines));

        return [
            'key' => $key,
            'name' => $name,
            'use_when' => $useWhen,
            'summary' => $summary,
            'description' => implode("\n\n", [
                "About the role\n{$about}",
                "What you will do\n{$list($duties)}",
                "What we are looking for\n{$list($requirements)}",
                "Good to have\n{$goodToHave}",
            ]),
        ];
    }
}
