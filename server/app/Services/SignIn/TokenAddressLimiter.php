<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Models\SignIn\Client;
use App\Models\SignIn\SignInSession;
use App\Services\RateLimits\SourceLimiter;
use App\Support\Api\AddressFacts;
use App\Support\Api\RefusalResponse;
use App\Support\RateLimits\IpAddress;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SignIn\SignInSettings;
use Illuminate\Http\Request;

/**
 * The limits of the token address, under the sign-in rate limit class (docs/design.md SEC-7, SEC-55,
 * API-14): counted by what the call presents, not by an address it shares.
 *
 * Every code and renewal of everyone signed in through one frontend comes from that frontend's one
 * address, so a call naming a registered client is counted against that client at that address, by the
 * number of its own setting; a caller elsewhere naming the same client has a count of its own. A call
 * naming no registered client is counted against its address by the sign-in class's number. Once the
 * library has read a code or a renewal value, its sign-in session is counted too, by the sign-in class's
 * number for a target, as one person's brake: anyone can name a client, and nobody but the client can
 * present that session's values.
 */
final readonly class TokenAddressLimiter
{
    /**
     * @param  SourceLimiter  $limiter  Counts, and answers a call over a limit.
     * @param  SettingsReader  $settings  The numbers.
     */
    public function __construct(
        private SourceLimiter $limiter,
        private SettingsReader $settings,
    ) {}

    /**
     * Count a call to the token address against the client it names at its address, or its address.
     *
     * @param  Request  $request  The call, whose connection the layer has read.
     * @return ?RefusalResponse The answer `overLimit` with `Retry-After` when the call is over the limit;
     *                          null when it may go on, already counted.
     */
    public function limitCall(Request $request): ?RefusalResponse
    {
        $address = AddressFacts::of($request)->callerAddress();
        $address = IpAddress::parse($address)?->countedAs() ?? $address;
        $clientId = $request->request->get('client_id');
        $count = is_string($clientId) && $clientId !== '' && Client::query()->whereKey($clientId)->where('revoked', false)->exists()
            ? [CountedBy::Address, 'client '.$clientId.' at '.$address, $this->settings->integer(SignInSettings::TOKEN_ADDRESS_PER_CLIENT)]
            : [CountedBy::Address, $address, $this->settings->integer(RateLimitSettings::perSource(RateLimitClass::SignIn))];
        $answer = $this->limiter->limitCounts(RateLimitClass::SignIn, [$count]);

        return $answer instanceof RefusalResponse ? $answer : null;
    }

    /**
     * Count a code or a renewal value against its sign-in session.
     *
     * @param  SignInSession  $session  The session the value was issued under.
     * @return ?RefusalResponse The answer `overLimit` with `Retry-After` when the session is over its
     *                          brake; null when it may go on, already counted.
     */
    public function limitSession(SignInSession $session): ?RefusalResponse
    {
        $answer = $this->limiter->limitCounts(RateLimitClass::SignIn, [[
            CountedBy::Target,
            'signInSession:'.$session->public_id,
            $this->settings->integer(RateLimitSettings::perTarget(RateLimitClass::SignIn)),
        ]]);

        return $answer instanceof RefusalResponse ? $answer : null;
    }
}
