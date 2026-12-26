<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * Through which credential, and with what scopes, an audited change was made (AUD-1, API-18):
 * a personal token's scopes say what its person chose for it.
 */
#[Example(['type' => 'token', 'scopes' => ['everything']])]
final readonly class AuditCredential
{
    /**
     * @param  CredentialType  $type  The type of credential.
     * @param  list<TokenScope>  $scopes  The token's scopes, when a token came; none for every other credential.
     * @param  ?Reference  $personalToken  The personal token, when one came: its id and the name its person gave it, named still after it is revoked or has ended, so that what one token did can be read after it leaked; null for every other credential.
     */
    public function __construct(
        public CredentialType $type,
        public array $scopes,
        #[References('personalToken')] public ?Reference $personalToken,
    ) {}
}
