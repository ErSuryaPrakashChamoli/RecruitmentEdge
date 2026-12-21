<?php

namespace App\Services\AI\Privacy;

/**
 * Pattern-based defence in depth for provider-bound text (Phase 8.1): email addresses, phone
 * numbers, identity numbers (PAN, Aadhaar, and those of other countries with a form of their own) and currency amounts. Names cannot be recognised by a
 * pattern — they are kept out by AiProjector and by the per-request AiSensitiveValues registry.
 */
class PiiPatternScrubber
{
    /** Written before or after an amount. Not PHP (pesos): that is a programming language with a version number. */
    private const string CURRENCIES = '(?-i:AED|SAR|QAR|OMR|KWD|BHD|INR|PKR|BDT|LKR|NPR|USD|CAD|AUD|NZD|SGD|HKD|GBP|EUR|CHF|SEK|NOK|DKK|PLN|CZK|HUF|RON|JPY|CNY|KRW|TWD|THB|MYR|IDR|VND|ZAR|KES|NGN|GHS|UGX|TZS|EGP|MAD|JOD|ILS|BRL|MXN|ARS|CLP|COP)';

    /**
     * kind => [pattern, replacement]. Order matters: emails before phone numbers.
     */
    private const array PATTERNS = [
        'email' => ['/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email removed]'],
        // Emirates ID, US social security, UK national insurance, Singapore NRIC.
        'national_id' => ['/\b784[\s\-]?\d{4}[\s\-]?\d{7}[\s\-]?\d\b|(?<![\w\-])\d{3}-\d{2}-\d{4}(?![\w\-])|\b[A-CEGHJ-PR-TW-Z]{2}\s?\d{2}\s?\d{2}\s?\d{2}\s?[A-D]\b|\b[STFGM]\d{7}[A-Z]\b/', '[id removed]'],
        'phone' => ['/(?<![\w\-])(?:\+?\d{1,3}[\s\-]?)?(?:\(?\d{2,5}\)?[\s\-]?)?[6-9]\d{4}[\s\-]?\d{5}(?![\w\-])|(?<![\w\/.:+\-])\+\d(?:[\s\-()]{0,2}\d){7,14}(?![\w\-])/', '[phone removed]'],
        'pan' => ['/\b[A-Z]{5}\d{4}[A-Z]\b/', '[id removed]'],
        'aadhaar' => ['/(?<![\w\-])[2-9]\d{3}[\s\-]?\d{4}[\s\-]?\d{4}(?![\w\-])/', '[id removed]'],
        'amount' => ['/(?:\p{Sc}|\bRs\.?|\b'.self::CURRENCIES.')\s?\d[\d,]*(?:\.\d+)?(?:\s?(?:lakhs?|lacs?|crores?|lpa|k))?|\b\d[\d,]*(?:\.\d+)?\s?'.self::CURRENCIES.'\b|\b\d+(?:\.\d+)?\s?(?:lpa|lakhs?|lacs?|crores?)\b/iu', '[amount removed]'],
    ];

    /**
     * @return array{text: string, counts: array<string, int>}
     */
    public function scrub(string $text): array
    {
        $counts = [];

        foreach (self::PATTERNS as $kind => [$pattern, $replacement]) {
            $text = (string) preg_replace($pattern, $replacement, $text, -1, $count);

            if ($count > 0) {
                $counts[$kind] = ($counts[$kind] ?? 0) + $count;
            }
        }

        return ['text' => $text, 'counts' => $counts];
    }
}
