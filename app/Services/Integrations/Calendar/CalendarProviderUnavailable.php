<?php

namespace App\Services\Integrations\Calendar;

use RuntimeException;

/**
 * A temporary provider failure (network error, 5xx, rate limit) while refreshing a token or
 * reading a calendar: retry later; the connection stays as it is.
 */
class CalendarProviderUnavailable extends RuntimeException {}
