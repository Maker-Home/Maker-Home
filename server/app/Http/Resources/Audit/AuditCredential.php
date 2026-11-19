<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;

/**
 * Through which credential, and with what scope, an audited change was made (docs/design.md AUD-1).
 */
final readonly class AuditCredential
{
    /**
     * @param  CredentialType  $type  The type of credential.
     * @param  ?TokenScope  $scope  The token's scope, when a token came.
     * @param  ?AuditPersonalToken  $personalToken  The personal token, when one came; null for every other credential.
     */
    public function __construct(
        public CredentialType $type,
        public ?TokenScope $scope,
        public ?AuditPersonalToken $personalToken,
    ) {}
}
