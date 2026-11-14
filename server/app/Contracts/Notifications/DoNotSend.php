<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\Enums\People\NotWorkingReason;

/**
 * The do-not-send list (docs/design.md MSG-6, R79): the addresses a transport reported as failing for
 * good or whose owner complained. It is the one fact for whether the system sends to an address by
 * itself, and a person's record shows the contact point as not working by asking it. An address leaves
 * it in one way: its owner uses a link the sign-in pages sent to it at their asking, which shows that it
 * receives and that its owner wants the mail. No operation and no admin takes one off.
 */
interface DoNotSend
{
    /**
     * Why an address is on the list, ignoring case; null when it is not.
     *
     * @param  string  $address  An email address, or a transport's own id for a chat account.
     */
    public function reasonFor(string $address): ?NotWorkingReason;

    /**
     * Which of some addresses are on the list, ignoring case, in one read.
     *
     * @param  list<string>  $addresses  Email addresses, or a transport's own ids for chat accounts.
     * @return list<string> Those listed, each in lower case.
     */
    public function listedAmong(array $addresses): array;

    /**
     * Take an address off the list, ignoring case, because a link sent to it was used. Inside the
     * caller's transaction, through the audit path, with somebody known to be acting.
     *
     * @param  string  $address  The address the used link was sent to.
     * @return bool Whether it was on the list.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function liftForUsedLink(string $address): bool;
}
