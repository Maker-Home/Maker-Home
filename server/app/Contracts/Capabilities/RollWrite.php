<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\BillingSwitch\SourceRollWanted;

/**
 * One write of the import source's member roll (docs/design.md MIG-42): what one person's record there
 * should show, and how it is found, and nothing more. It carries no name of the organization or of this
 * system, and of the person only what finding the record or making it needs: the source's id from the
 * link; the email address, by which a record is found only where the person has no link; the two names,
 * which a record found by the address must carry to be taken for theirs, and which are sent only to add
 * a record; the source's level, only to add one, since the write in force keeps the level the record has;
 * and the last day paid here, only to put a record in force. Each of the three is made by its own
 * constructor, so no other mix can be sent.
 */
final readonly class RollWrite
{
    /**
     * @param  SourceRollWanted  $wanted  What the record should show.
     * @param  ?string  $sourcePersonId  The source's id for the person's record, from the link; null where they have none.
     * @param  ?string  $email  The person's email address, by which a record is found where they have no link; null where they have a link or no address.
     * @param  ?string  $firstName  The person's first name: a record found by the address must carry it, and it is sent only to add a record; null where they have a link.
     * @param  ?string  $lastName  Their last name, as the first.
     * @param  ?string  $sourcePlanId  The source's id for the level of the plan here, sent only to add a record.
     * @param  ?string  $paidThrough  The last day paid here, `Y-m-d`, sent only to put a record in force.
     */
    private function __construct(
        public SourceRollWanted $wanted,
        public ?string $sourcePersonId,
        public ?string $email,
        public ?string $firstName = null,
        public ?string $lastName = null,
        public ?string $sourcePlanId = null,
        public ?string $paidThrough = null,
    ) {}

    /**
     * The record in force, paid through a day.
     *
     * @param  ?string  $sourcePersonId  The source's id for the record; null where the person has no link.
     * @param  ?string  $email  The email address it is found by where there is no link; null for none.
     * @param  string  $paidThrough  The last day paid here, `Y-m-d`.
     * @param  ?string  $firstName  The first name a record found by the address must carry; null where there is a link.
     * @param  ?string  $lastName  The last name, likewise.
     *
     * @throws \InvalidArgumentException When it gives no way to find the record, or the day is not a day.
     */
    public static function inForce(?string $sourcePersonId, ?string $email, string $paidThrough, ?string $firstName = null, ?string $lastName = null): self
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $paidThrough);
        if ($day === false || $day->format('Y-m-d') !== $paidThrough) {
            throw new \InvalidArgumentException('The last day paid is a day, Y-m-d.');
        }

        return self::found(new self(SourceRollWanted::InForce, $sourcePersonId, $email, $firstName, $lastName, paidThrough: $paidThrough));
    }

    /**
     * The record not in force.
     *
     * @param  ?string  $sourcePersonId  The source's id for the record; null where the person has no link.
     * @param  ?string  $email  The email address it is found by where there is no link; null for none.
     * @param  ?string  $firstName  The first name a record found by the address must carry; null where there is a link.
     * @param  ?string  $lastName  The last name, likewise.
     *
     * @throws \InvalidArgumentException When it gives no way to find the record.
     */
    public static function notInForce(?string $sourcePersonId, ?string $email, ?string $firstName = null, ?string $lastName = null): self
    {
        return self::found(new self(SourceRollWanted::NotInForce, $sourcePersonId, $email, $firstName, $lastName));
    }

    /**
     * A record added for a person the source has none of, in force on a level; one found by the email
     * address that carries their names is adopted instead.
     *
     * @param  string  $email  The person's email address.
     * @param  string  $firstName  Their first name.
     * @param  string  $lastName  Their last name; empty where they gave one name.
     * @param  string  $sourcePlanId  The source's id for the level.
     *
     * @throws \InvalidArgumentException When the email address, the first name or the level is empty.
     */
    public static function added(string $email, string $firstName, string $lastName, string $sourcePlanId): self
    {
        if (trim($sourcePlanId) === '') {
            throw new \InvalidArgumentException('A record is added at a level.');
        }

        return self::found(new self(SourceRollWanted::Added, null, $email, $firstName, $lastName, $sourcePlanId));
    }

    /**
     * Whether the record is found by its id, from the person's link; where not, it is found by the email
     * address alone.
     */
    public function byLink(): bool
    {
        return $this->sourcePersonId !== null;
    }

    /**
     * Whether a record found by the email address carries this person's names: the first and the last
     * joined, compared with case folded and each run of space taken as one, so a name split another way at
     * the source still matches.
     *
     * @param  string  $firstName  The record's first name.
     * @param  string  $lastName  The record's last name.
     */
    public function namesMatch(string $firstName, string $lastName): bool
    {
        return $this->firstName !== null && self::folded($firstName.' '.$lastName) === self::folded($this->firstName.' '.$this->lastName);
    }

    /**
     * A write that gives a way to find the record: the link's id, or with no link the email address and
     * the names to hold a record found by it to.
     *
     * @param  self  $write  The write.
     *
     * @throws \InvalidArgumentException When it gives none.
     */
    private static function found(self $write): self
    {
        if ($write->sourcePersonId !== null && trim($write->sourcePersonId) === '') {
            throw new \InvalidArgumentException('A link names the source\'s id.');
        }
        if ($write->sourcePersonId === null && ($write->email === null || trim($write->email) === '' || $write->firstName === null || trim($write->firstName) === '')) {
            throw new \InvalidArgumentException('A record with no link is found by an email address, held to the person\'s names.');
        }

        return $write;
    }

    /**
     * A name as it is compared: case folded, trimmed, and each run of space one space.
     *
     * @param  string  $name  The name.
     */
    private static function folded(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }
}
