<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\Sessions\RegistrationOther;

/**
 * Another person the caller may register for a session (EVT-3, EVT-12): a person of their
 * household or a child of theirs, whether they are under 18, and whether registering them now would pass
 * every check before the payment, in the types the caller's own answer uses, worked out for that person
 * alone. A refusal names until when where it has an end, and never why another adult cannot register.
 */
#[Example(['under18' => true, 'mayRegister' => true])]
final readonly class SessionOther
{
    /**
     * @param  Reference  $person  The person.
     * @param  bool  $under18  Whether they are under 18 now.
     * @param  bool  $mayRegister  Whether registering them now, alone, would pass every check before the payment.
     * @param  ?SessionMissing  $missing  What keeps them from being registered now, alone; null where nothing does. A person whom the session takes only with a guardian is `guardianNeeded`, and is registered with a guardian of theirs in the same call.
     */
    public function __construct(
        #[References('person')] public Reference $person,
        public bool $under18,
        public bool $mayRegister,
        public ?SessionMissing $missing,
    ) {}

    /**
     * The answer of what the registrations part found.
     *
     * @param  RegistrationOther  $other  The person, and the checks asked of them.
     * @param  ?list<VisibilityClass>  $seen  The classes the caller sees of the person, read for all the others at once; null where the writer asks.
     */
    public static function of(RegistrationOther $other, ?array $seen = null): self
    {
        return new self(
            Reference::of($other->person, $seen),
            $other->under18,
            $other->whyNot === null,
            $other->whyNot === null ? null : new SessionMissing($other->whyNot->code, $other->whyNot->message),
        );
    }
}
