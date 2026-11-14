<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendAuthenticators;

/**
 * An authenticator app just set up (docs/design.md SEC-2): its record, and the person's new recovery codes,
 * which come with every factor set up, replace the set they had and are answered this once and never
 * again.
 */
final readonly class ConfirmedAuthenticator
{
    /**
     * @param  AuthenticatorApp  $authenticator  The app's record.
     * @param  list<string>  $recoveryCodes  The person's new recovery codes, as they are shown.
     */
    public function __construct(
        public AuthenticatorApp $authenticator,
        #[\SensitiveParameter] public array $recoveryCodes,
    ) {}
}
