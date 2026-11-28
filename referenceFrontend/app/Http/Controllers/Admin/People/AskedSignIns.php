<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\PendingCall;
use App\ApiClient\PersonalTokenList;
use App\ApiClient\SignInSessionList;

/**
 * The reads of the Sign-ins and tokens card that {@see PersonSignIns::ask()} added to the request's pool,
 * from which {@see PersonSignIns::drawn()} draws the card.
 */
final readonly class AskedSignIns
{
    /**
     * @param  string  $personId  The person.
     * @param  ?string  $tokensCursor  The cursor of the page of tokens, read once the sessions are shown; null for the first.
     * @param  PendingCall<SignInSessionList>  $sessions  The read of the page of sessions.
     * @param  ?PendingCall<PersonalTokenList>  $tokens  The read of the page of tokens, where {@see PersonSignIns::askTokens()} asked it once the sessions were shown; null where it was not asked.
     */
    public function __construct(
        public string $personId,
        public ?string $tokensCursor,
        public PendingCall $sessions,
        public ?PendingCall $tokens = null,
    ) {}
}
