<?php

declare(strict_types=1);

namespace App\Support\System;

use App\Services\System\PublicIdRewrite;

/**
 * What a run of {@see PublicIdRewrite} changed.
 */
final readonly class PublicIdRewriteReport
{
    /**
     * @param  array<string, int>  $given  How many rows of each table were given a new id.
     * @param  array<string, int>  $named  How many rows of each `table.column` that names a record by its id were written again.
     * @param  int  $rechained  How many entries of the audit trail were given a new fingerprint.
     * @param  list<array{name: string, old: string, new: string}>  $clients  Each registered client given a new id, which a frontend's configuration names.
     */
    public function __construct(
        public array $given,
        public array $named,
        public int $rechained,
        public array $clients,
    ) {}
}
