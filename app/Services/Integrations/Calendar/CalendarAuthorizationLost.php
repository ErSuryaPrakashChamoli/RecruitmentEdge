<?php

namespace App\Services\Integrations\Calendar;

use DomainException;

/**
 * The account owner revoked the app's access, or the grant expired (OAuth invalid_grant): the
 * connection is unusable until the employee connects the calendar again. Never retried.
 */
class CalendarAuthorizationLost extends DomainException {}
