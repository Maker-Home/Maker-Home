<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Models\People\Person;

/**
 * Who one notification goes to (docs/design.md NTF-1, MSG-2): a person, at the addresses they have; a
 * person at one email address of theirs that is no longer where messages go, as the notice of a changed
 * sign-in address is sent to the old address; a person by text at one number of theirs that nobody has
 * confirmed yet, as the code that confirms it is sent; an email address that is no person's, as the email
 * that asks the owner of an address a stranger typed to confirm a mailing list sign-up is (MSG-3, SEC-14),
 * which goes by email alone, is never known to be anyone's, and so is held to the day's cap of an address
 * nobody confirmed and carries no value a person typed; or a shared place. It is what Laravel's
 * notification system calls the notifiable.
 */
final readonly class Recipient
{
    /**
     * @param  ?Person  $person  The person; null for a shared place and for an address alone.
     * @param  ?string  $email  The one email address to use in place of the person's own, or the address
     *                          alone; null for the person's own.
     * @param  ?SharedPlace  $place  The shared place; null for a person.
     * @param  ?string  $phone  The one number, in full form, a text goes to in place of the person's own; null for theirs.
     */
    private function __construct(
        public ?Person $person,
        public ?string $email,
        public ?SharedPlace $place,
        public ?string $phone = null,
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
     * A person, by text at one number only, which is not yet confirmed as theirs (MSG-9, SEC-14).
     *
     * @param  Person  $person  The person.
     * @param  string  $phone  The number, in full form ({@see PhoneNumbers}).
     */
    public static function personAtNumber(Person $person, string $phone): self
    {
        return new self($person, null, null, $phone);
    }

    /**
     * An email address alone, that is no person's on record.
     *
     * @param  string  $email  The address.
     */
    public static function address(string $email): self
    {
        return new self(null, $email, null);
    }

    /**
     * Whether it is an email address alone, with no person and no shared place.
     */
    public function isAddressAlone(): bool
    {
        return $this->person === null && $this->place === null && $this->email !== null;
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
     * twice: the person's id and the address or the number named, the address alone, or the place.
     */
    public function identity(): string
    {
        if ($this->place !== null) {
            return 'place:'.$this->place->pluginId->value.':'.$this->place->place;
        }
        if ($this->person === null) {
            return 'address:'.mb_strtolower($this->email ?? '');
        }
        $person = 'person:'.$this->person->public_id.':'.mb_strtolower($this->email ?? '');

        return $this->phone === null ? $person : $person.':phone:'.$this->phone;
    }
}
