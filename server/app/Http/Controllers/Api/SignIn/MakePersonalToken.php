<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Http\Requests\SignIn\MakePersonalTokenRequest;
use App\Http\Resources\SignIn\MadePersonalToken;
use App\Http\Resources\SignIn\PersonalToken;
use App\Models\People\Person;
use App\Services\SignIn\PersonalTokenScopes;
use App\Services\SignIn\PersonalTokenService;
use App\Support\Api\AddressDetails;
use App\Support\Refusal;

/**
 * Make a personal token (docs/design.md API-18, APP-6, PRM-14, R52): a member's token for their own
 * scripts, shown this once. It does everything its person may do at each call, or only what its person
 * chooses for it now, up to what they could do themselves; the choice is never changed after. It ends at the
 * time the setting gives, or when the member revokes it, and does not work while they are suspended.
 * Making one asks a standing reauthentication (SEC-59), so a browser's token alone cannot make one that lasts for
 * months, and no personal token or key makes one (PRM-14).
 */
final readonly class MakePersonalToken
{
    /**
     * @param  PersonalTokenService  $tokens  The personal tokens.
     * @param  PersonalTokenScopes  $scopes  What the person may choose for it.
     */
    public function __construct(
        private PersonalTokenService $tokens,
        private PersonalTokenScopes $scopes,
    ) {}

    /**
     * Make it.
     *
     * @param  MakePersonalTokenRequest  $request  Its name, and what it may do.
     * @param  Person  $personId  The person the path named, whom the caller reaches.
     * @return MadePersonalToken|Refusal A refusal with code `permissionNotHeld` for an entry the person could
     *                                   not use now, saying which, or `unavailable` for a narrowed token
     *                                   while the server's database is being upgraded.
     */
    public function __invoke(MakePersonalTokenRequest $request, Person $personId): MadePersonalToken|Refusal
    {
        $chosen = $this->scopes->chosen($personId, $request->scopes());
        if ($chosen instanceof Refusal) {
            return $chosen;
        }
        $made = $this->tokens->make($personId, $request->name(), AddressDetails::of($request)->callerAddress(), $chosen);

        return new MadePersonalToken(PersonalToken::of($made->session, null), $made->token);
    }
}
