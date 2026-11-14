<?php

declare(strict_types=1);

namespace App\Support\Secrets;

/**
 * A stored value the keyring cannot read (docs/design.md SEC-64): not in the encrypted form, made under a
 * master key this process does not hold, damaged, or encrypted for another purpose. It is the one failure
 * the keyring's reading throws, so a caller can tell a value nobody here can decrypt from every other
 * failure, a database's or a lock's, which keeps its own words.
 */
final class UnreadableSecret extends \RuntimeException {}
