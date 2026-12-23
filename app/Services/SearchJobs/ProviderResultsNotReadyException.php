<?php

namespace App\Services\SearchJobs;

use RuntimeException;

/**
 * The provider service reports the job completed but its /results endpoint is
 * not ready yet (HTTP 409 not_ready). This is RETRYABLE: the runner must leave
 * the search job running (fingerprint intact) and try again on a later tick -
 * it must never be treated as "no results".
 */
class ProviderResultsNotReadyException extends RuntimeException
{
}
