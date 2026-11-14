<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

/**
 * Thrown inside a link's press when what the link does cannot be done after all, so the press's
 * transaction rolls back and the link stays as it was (docs/design.md R96): a press that did nothing
 * never leaves a used link that a second press would take for done. Caught by the press itself.
 */
final class NothingDone extends \RuntimeException {}
