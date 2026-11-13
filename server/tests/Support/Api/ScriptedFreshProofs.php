<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\FreshProofVerifier;
use App\Enums\Catalogue\FreshProof;
use App\Support\Api\Caller;

/**
 * The fresh-proof records for tests: a proof counts once the test has given it, and every question asked
 * is kept.
 */
final class ScriptedFreshProofs implements FreshProofVerifier
{
    /** Whether a proof has been given. */
    public bool $given = false;

    /** @var list<array{FreshProof, string, list<string>}> Each question: what was asked, the operation, the ids. */
    public array $asked = [];

    /**
     * Whether a proof counts.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  FreshProof  $asked  What is asked for.
     * @param  string  $operationId  The operation.
     * @param  list<string>  $recordIds  The ids in the path.
     */
    #[\Override]
    public function hasProof(Caller $caller, FreshProof $asked, string $operationId, array $recordIds): bool
    {
        $this->asked[] = [$asked, $operationId, $recordIds];

        return $this->given;
    }
}
