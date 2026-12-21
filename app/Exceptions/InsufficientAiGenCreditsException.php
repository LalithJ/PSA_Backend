<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised by AiGenCreditService when the user has no AI-generation credits.
 *
 * Dedicated type so MessageController can map it to a 403 without string
 * matching on exception messages (N4): an upstream provider error whose body
 * happens to contain the old phrase must NOT be classified as "insufficient
 * credits".
 */
class InsufficientAiGenCreditsException extends RuntimeException
{
}
