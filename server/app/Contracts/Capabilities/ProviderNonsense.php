<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A provider answered with something its contract does not allow (docs/design.md INT-11). The value
 * objects of the contracts throw it from their constructors, so an answer that breaks a rule never
 * reaches the core: the guard records it as a fault of the kind `nonsense`.
 */
final class ProviderNonsense extends \UnexpectedValueException {}
