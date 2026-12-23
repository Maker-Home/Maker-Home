<?php

declare(strict_types=1);

namespace App\Support\Audit;

/**
 * An update or a delete of a record whose row is gone: another caller deleted it after this one loaded
 * it. Nothing was written and no entry is held, and to a person it means the record is not found.
 */
final class RecordGone extends \RuntimeException {}
