<?php

namespace App\Services\Integrations\Calendar;

use DomainException;

/**
 * The account owner unticked a permission the integration cannot work without on the provider's
 * consent screen. Nothing is stored; the message tells the employee what to allow.
 */
class CalendarScopesNotGranted extends DomainException {}
