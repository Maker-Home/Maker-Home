<?php

declare(strict_types=1);

namespace App\Support\EventGround;

use App\Contracts\EventGround\RegistrationFacts;
use App\Enums\EventGround\RegistrationState;
use App\Support\Refusal;

/**
 * What one event is to one person ({@see RegistrationFacts}): the registration they hold for it that was
 * not canceled, if any, and whether they may register for it now. Where they may not, the refusal is what
 * registering would answer now, its message the server's words of what is missing and how to get it.
 */
final readonly class RegistrationFact
{
    /**
     * @param  ?string  $registrationId  The public id of the registration they hold that was not canceled; null for none.
     * @param  ?RegistrationState  $state  Where that registration stands; null for none.
     * @param  bool  $mayRegister  Whether registering now would pass every check before the payment.
     * @param  ?Refusal  $whyNot  What registering would answer now where they may not; null where they may, or hold a registration.
     *
     * @throws \InvalidArgumentException When a registration is given without its state, or the facts disagree.
     */
    public function __construct(
        public ?string $registrationId,
        public ?RegistrationState $state,
        public bool $mayRegister,
        public ?Refusal $whyNot,
    ) {
        if (($registrationId === null) !== ($state === null)) {
            throw new \InvalidArgumentException('A registration is given with its state, and only then.');
        }
        if ($mayRegister && ($registrationId !== null || $whyNot !== null)) {
            throw new \InvalidArgumentException('A person who may register holds no registration and is refused nothing.');
        }
    }
}
