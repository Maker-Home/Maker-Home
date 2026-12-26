<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendAuthenticators;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * An authenticator app just set up (SEC-2, SEC-10): its record, and the person's new
 * recovery codes, each of the person's sign-in class. The codes come with every factor set up, replace the
 * set they had and are answered this once and never again: a second press of the same set-up within
 * seconds is answered with the same app and none.
 */
#[Example(['recoveryCodes' => ['7kq2-m9xd', 'p4tw-z8hn', 'c6vr-b3sy']])]
final readonly class ConfirmedAuthenticator implements PersonRecordResource
{
    /**
     * @param  AuthenticatorApp  $authenticator  The app's record.
     * @param  list<string>  $recoveryCodes  The person's new recovery codes, as they are shown; empty in the answer to the
     *                                       same confirm sent again moments later, since the first answer carried them.
     * @param  PublicId  $personId  The person whose app it is; not a field.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public AuthenticatorApp $authenticator,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] #[\SensitiveParameter] public array $recoveryCodes,
        private PublicId $personId,
    ) {}

    /**
     * The person it is about.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
