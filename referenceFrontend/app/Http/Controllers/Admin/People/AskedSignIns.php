<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\PendingCall;
use App\ApiClient\PersonalTokenList;
use App\ApiClient\SignInSessionList;

/**
 * The later pages of the Sign-ins and tokens card that {@see PersonSignIns::ask()} added to the request's
 * pool, where the address asks for one, from which with the person's read {@see PersonSignIns::drawn()}
 * draws the card.
 */
final readonly class AskedSignIns
{
    /**
     * @param  ?PendingCall<SignInSessionList>  $sessions  The later page of sessions; null where the card draws the first, as the person's read included it.
     * @param  ?PendingCall<PersonalTokenList>  $tokens  The later page of tokens; null where the card draws the first, as the person's read included it.
     */
    public function __construct(
        public ?PendingCall $sessions = null,
        public ?PendingCall $tokens = null,
    ) {}
}
