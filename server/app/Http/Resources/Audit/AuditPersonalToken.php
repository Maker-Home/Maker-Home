<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Support\PublicId;

/**
 * The personal token an audited change was made with (docs/design.md AUD-1, API-18): its id and the name
 * its person gave it, named still after it is revoked or has ended, so that what one token did can be
 * read after it leaked. It is never the token.
 */
final readonly class AuditPersonalToken
{
    /**
     * @param  PublicId  $id  The personal token's id. It is not the token.
     * @param  string  $name  What its person called it.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}
}
