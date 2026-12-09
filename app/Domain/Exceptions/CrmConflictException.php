<?php

namespace App\Domain\Exceptions;

use RuntimeException;

/**
 * A contact, deal or pipeline asked to do what its current state does not
 * allow — retiring the last stage of a pipeline, deleting a contact who still
 * has deals. Answered as 409 with a message that names the way out.
 */
class CrmConflictException extends RuntimeException {}
