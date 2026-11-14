<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendProof;

use App\Support\PublicId;

/**
 * A fresh proof's emailed link, opened in the browser signed in to the session that asked (docs/design.md
 * SEC-59, SEC-20): the proof it gives and what is about to be done. Opening gives nothing; a press does.
 */
final readonly class OpenedFreshProofLink
{
    /**
     * @param  PublicId  $freshProofId  The proof the link gives.
     * @param  string  $action  What is about to be done, as one sentence in the server's own words.
     * @param  list<string>  $records  The records it is for, each in its part's words or by its id; empty for an action on no one record.
     */
    public function __construct(
        public PublicId $freshProofId,
        public string $action,
        public array $records,
    ) {}
}
