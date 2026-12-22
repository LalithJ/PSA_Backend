<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised by CreditService when the user has no reveal credits left.
 *
 * Dedicated type so callers (e.g. ContactRevealController::processDiscovery)
 * map exactly this condition to 403 and rethrow unrelated RuntimeExceptions
 * instead of swallowing them as "insufficient credits" (U9).
 */
class InsufficientRevealCreditsException extends RuntimeException
{
}
