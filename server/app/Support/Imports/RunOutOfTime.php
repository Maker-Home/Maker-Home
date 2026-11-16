<?php

declare(strict_types=1);

namespace App\Support\Imports;

/**
 * A run came so near its time limit that one more call to its source might not end inside it
 * (docs/design.md MIG-3, R86): the run stops between pages and fails with a sentence that says so and how
 * far it had come. Thrown out of the reading, before anything is placed, so a dry run leaves nothing
 * behind and a real run changes nothing; caught by the run.
 */
final class RunOutOfTime extends \RuntimeException {}
