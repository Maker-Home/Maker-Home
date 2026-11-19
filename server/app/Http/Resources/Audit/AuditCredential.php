<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;

/**
 * Through which credential, and with what scopes, an audited change was made (docs/design.md AUD-1, API-18):
 * a personal token's scopes say what its person chose for it.
 */
final readonly class AuditCredential
{
    /**
     * @param  CredentialType  $type  The type of credential.
     * @param  list<TokenScope>  $scopes  The token's scopes, when a token came; none for every other credential.
     * @param  ?AuditPersonalToken  $personalToken  The personal token, when one came; null for every other credential.
     */
    public function __construct(
        public CredentialType $type,
        public array $scopes,
        public ?AuditPersonalToken $personalToken,
    ) {}
}
