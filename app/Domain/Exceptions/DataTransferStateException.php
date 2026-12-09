<?php

namespace App\Domain\Exceptions;

use RuntimeException;

/**
 * An import or export asked to do something its current state does not
 * allow — run before its dry run, undo twice. Answered as 409: the request
 * was well-formed, the record is simply not where the person thought.
 */
class DataTransferStateException extends RuntimeException {}
