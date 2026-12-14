<?php

namespace App\Domain\Leads;

use RuntimeException;

/**
 * A form that cannot take a lead right now: the tenant has no active pipeline
 * at all. The visitor is told the form is unavailable; nothing is stored.
 */
class LeadFormUnavailableException extends RuntimeException {}
