<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Models\People\Person;

/**
 * Who one notification goes to (docs/design.md NTF-1, MSG-2): a person, at the addresses they have; a
 * person at one email address of theirs that is no longer where messages go, as the notice of a changed
 * sign-in address is sent to the old address; or a shared place. It is what Laravel's notification
 * system calls the notifiable.
 */
final readonly class Recipient
{
    /**
     * @param  ?Person  $person  The person; null for a shared place.
     * @param  ?string  $email  The one email address to use in place of the person's own; null for theirs.
     * @param  ?SharedPlace  $place  The shared place; null for a person.
     */
    private function __construct(
        public ?Person $person,
        public ?string $email,
        public ?SharedPlace $place,
    ) {}

    /**
     * A person, at the addresses they have.
     *
     * @param  Person  $person  The person.
     */
    public static function person(Person $person): self
    {
        return new self($person, null, null);
    }

    /**
     * A person, by email at one address of theirs only.
     *
     * @param  Person  $person  The person.
     * @param  string  $email  The address.
     */
    public static function personAt(Person $person, string $email): self
    {
        return new self($person, $email, null);
    }

    /**
     * A shared place.
     *
     * @param  SharedPlace  $place  The place.
     */
    public static function place(SharedPlace $place): self
    {
        return new self(null, null, $place);
    }

    /**
     * What tells this recipient from another of the same notification, so a repeat is sent to nobody
     * twice: the person's id and the address named, or the place.
     */
    public function identity(): string
    {
        return $this->place !== null
            ? 'place:'.$this->place->providerId->value.':'.$this->place->place
            : 'person:'.($this->person === null ? '' : $this->person->public_id).':'.mb_strtolower($this->email ?? '');
    }
}
