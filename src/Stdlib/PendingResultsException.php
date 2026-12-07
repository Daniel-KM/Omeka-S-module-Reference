<?php declare(strict_types=1);

namespace Reference\Stdlib;

/**
 * The references are prepared in a job, because they are slow to compute.
 */
class PendingResultsException extends \RuntimeException
{
}
