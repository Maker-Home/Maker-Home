<?php

declare(strict_types=1);

namespace App\Support\Audit;

/**
 * An audited model was written where the audit path cannot record it: outside a transaction, with
 * nobody known to be acting, with a column whose audit class is not declared, or on a connection that
 * is not guarded.
 *
 * Thrown, not returned (docs/codingStandards.md, prevention not janitors): the guard throws outside its
 * safe context, and the code that wrote is the bug.
 */
final class AuditPathViolation extends \LogicException {}
