<?php

namespace App\Services;

use App\Services\Metrics\MetricPeriod;
use Carbon\CarbonImmutable;

/**
 * What the candidate puts in their place to sign in an offer letter: the picture of their signature (a file made by
 * SignaturePicture), their name and when they signed.
 */
final readonly class CandidateSignOff
{
    /** Where the candidate signed, as the letter says it. */
    public const string PLACE = 'Online';

    public function __construct(
        public string $picture,
        public string $name,
        public CarbonImmutable $signedAt,
    ) {}

    /**
     * The day and time they signed, by the organisation's clock.
     */
    public function date(): string
    {
        return $this->signedAt->setTimezone(MetricPeriod::timezone())->format('d M Y, g:i A');
    }
}
