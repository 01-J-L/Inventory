<?php

declare(strict_types=1);

namespace App\Services;

/** Thrown inside a savepoint to roll back a validation dry run (ImportService). @internal */
final class ImportDryRun extends \RuntimeException
{
}
