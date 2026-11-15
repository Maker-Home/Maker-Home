<?php

declare(strict_types=1);

namespace App\Http\Resources\Recovery;

/**
 * The requests to save a method that one call made (docs/design.md PAY-49): one for each person named, in
 * their order, a request that still waited for the same reason among them. Their messages go afterwards,
 * as steps of each request's sequence.
 */
final readonly class RecoveryMethodRequestBatch
{
    /**
     * @param  list<RecoveryMethodRequest>  $requests  The requests, in the order the people were named.
     */
    public function __construct(
        public array $requests,
    ) {}
}
