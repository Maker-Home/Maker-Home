<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Http\Requests\SignIn\MakePersonalTokenRequest;
use App\Http\Resources\SignIn\MadePersonalToken;
use App\Http\Resources\SignIn\PersonalToken;
use App\Models\People\Person;
use App\Services\SignIn\PersonalTokenService;
use App\Support\Api\AddressFacts;

/**
 * Make a personal token (docs/design.md API-18, APP-6, PRM-14, R52): a member's token for their own
 * scripts, shown this once. Its scope is fixed: it reads the member's own records and acts for the
 * member, carries none of their roles, and can do nothing that asks for a reauthentication. It ends at the
 * time the setting gives, or when the member revokes it, and does not work while they are suspended.
 * Making one asks a standing reauthentication (SEC-59), so a browser's token alone cannot make one that lasts for
 * months, and a personal token, which can give no reauthentication, can never make another.
 */
final readonly class MakePersonalToken
{
    /**
     * @param  PersonalTokenService  $tokens  The personal tokens.
     */
    public function __construct(private PersonalTokenService $tokens) {}

    /**
     * Make it.
     *
     * @param  MakePersonalTokenRequest  $request  Its name.
     * @param  Person  $personId  The person the path named, whom the caller reaches.
     */
    public function __invoke(MakePersonalTokenRequest $request, Person $personId): MadePersonalToken
    {
        $made = $this->tokens->make($personId, $request->name(), AddressFacts::of($request)->callerAddress());

        return new MadePersonalToken(PersonalToken::of($made->session, null), $made->token);
    }
}
