<?php

declare(strict_types=1);

namespace App\Support\Files;

/**
 * A stored file whose bytes are not what was kept (docs/design.md SEC-17): it does not decrypt with its
 * key, it was cut short or carries more after its end, or its size or its SHA-256 is not the one its
 * record holds. Nothing should ever make one, so it is thrown, not answered.
 */
final class StoredFileDamaged extends \RuntimeException {}
