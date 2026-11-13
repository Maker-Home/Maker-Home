<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialKind;

/**
 * Through which credential, and with what scope, an audited change was made (docs/design.md AUD-1).
 */
final readonly class AuditCredential
{
    /**
     * @param  CredentialKind  $kind  The kind of credential.
     * @param  ?TokenScope  $scope  The token's scope, when a token came.
     */
    public function __construct(
        public CredentialKind $kind,
        public ?TokenScope $scope,
    ) {}
}
