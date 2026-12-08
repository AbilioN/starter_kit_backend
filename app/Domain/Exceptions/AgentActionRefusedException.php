<?php

namespace App\Domain\Exceptions;

use RuntimeException;

/**
 * A confirmed proposal that is not performed after all: the record changed or
 * vanished after the person read the card, or a rule refuses it now (their own
 * account, the organisation owner, a system record). The message is for the
 * person, in their language; the card shows it and the proposal is marked
 * failed, since confirming it again would be refused the same way.
 */
class AgentActionRefusedException extends RuntimeException
{
}
