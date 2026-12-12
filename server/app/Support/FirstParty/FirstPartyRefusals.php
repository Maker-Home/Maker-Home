<?php

declare(strict_types=1);

namespace App\Support\FirstParty;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * The refusals of the first-party step (docs/design.md API-3, API-13, SEC-21), each written once. Their
 * words are for a stranger: none says which of the step's checks a key failed, beyond the header at fault.
 */
final class FirstPartyRefusals
{
    /**
     * The call states no address of the person it is made for.
     *
     * @param  string  $header  The header the address is stated in.
     */
    public static function noStatedAddress(string $header): Refusal
    {
        return StandardRefusals::invalidArgument(
            [$header => 'A first-party call states the address of the person it is made for.'],
            'A first-party operation is called with the caller\'s address stated in '.$header.'.',
        );
    }

    /**
     * The frontend's address is missing, is not an origin, or is not one of the key's own client's.
     */
    public static function originNotTheClients(): Refusal
    {
        return StandardRefusals::invalidArgument(
            [FirstPartyCall::ORIGIN_HEADER => 'This is not an address of the frontend this key serves.'],
            'A first-party operation is called with the frontend\'s own address in '.FirstPartyCall::ORIGIN_HEADER.': the scheme, the host and any port of one of the return addresses of the client the key names.',
        );
    }

    /**
     * A person's token came with an operation that takes the key alone.
     */
    public static function tokenNotTaken(): Refusal
    {
        return StandardRefusals::invalidArgument(
            ['Authorization' => 'This operation takes no token.'],
            'This operation is called with the frontend\'s key alone. A token sent with it is refused, so that nothing is done as the person the token names.',
        );
    }

    /**
     * Another call of the same browser held its session for longer than one may wait.
     */
    public static function browserBusy(): Refusal
    {
        return new Refusal(
            RefusalCode::Unavailable,
            'Another request from this browser is still being answered. Please try again.',
            'Another call stating the same browser handle held its session for longer than a call waits. Retry-After gives the seconds to wait.',
        );
    }

    /**
     * The browser is not signed in to the sign-in session the token names.
     */
    public static function signInNeeded(): Refusal
    {
        return new Refusal(
            RefusalCode::SignInNeeded,
            'Please sign in again.',
            'The browser the handle names is not signed in to the sign-in session the token belongs to.',
        );
    }
}
