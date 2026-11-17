<?php

declare(strict_types=1);

namespace App\Services\CalendarFeeds;

use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Models\People\Person;
use App\Support\Api\AddressFacts;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Who reads a person's private calendar feed (docs/design.md EVT-14, API-23, SEC-12): whoever holds the
 * secret of its address, which is the credential. A wrong secret is counted as a refused credential
 * against the caller's address, and answered exactly as a person who does not exist.
 */
final readonly class CalendarFeedCallers
{
    /**
     * @param  CalendarFeeds  $feeds  The secret's check.
     * @param  RefusedCredentialLimit  $refused  Counts a wrong secret.
     */
    public function __construct(
        private CalendarFeeds $feeds,
        private RefusedCredentialLimit $refused,
    ) {}

    /**
     * Whether a call holds the secret of a person's feed address now: true, or the refusal `notFound`, as
     * for a person who does not exist, once the wrong secret is counted; `overLimit` once the caller's
     * address is past its number of refused credentials.
     *
     * @param  Request  $request  The call.
     * @param  Person  $person  The person its path names.
     * @param  string  $secret  The secret sent.
     */
    public function proven(Request $request, Person $person, #[\SensitiveParameter] string $secret): true|Refusal
    {
        if ($this->feeds->holdsSecret($person, $secret)) {
            return true;
        }
        $over = $this->refused->refusedCredential(AddressFacts::of($request)->callerAddress());

        return $over === null ? StandardRefusals::notFound() : StandardRefusals::overLimit();
    }
}
