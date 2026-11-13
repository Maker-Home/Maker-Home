<?php

declare(strict_types=1);

namespace App\Support\Integrations;

/**
 * A provider's manifest cannot be read as a manifest (docs/design.md INT-2): the folder is not listed,
 * and the message says what is wrong with it, for the admin who placed it.
 */
final class ManifestRefused extends \RuntimeException {}
