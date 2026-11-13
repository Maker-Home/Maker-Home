<?php

declare(strict_types=1);

namespace App\Support\Audit;

/**
 * An update or a delete of a record whose row is no longer stored: another caller deleted it after this
 * one loaded it. Nothing was written and no entry is held.
 *
 * Thrown from the audit path, which reads the stored row before it writes; a caller that answers a
 * person treats it as the record not being found.
 */
final class RecordGone extends \RuntimeException {}
