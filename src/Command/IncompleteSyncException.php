<?php

declare(strict_types=1);

namespace App\Command;

/**
 * A sync that couldn't read everything its source lists: what it did read is saved and mailed,
 * then the run counts as failed, so the status page shows it.
 */
class IncompleteSyncException extends \RuntimeException
{
}
