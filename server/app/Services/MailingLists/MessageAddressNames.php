<?php

declare(strict_types=1);

namespace App\Services\MailingLists;

use App\Enums\People\ContactPointType;
use App\Models\MailingLists\MessageAddress;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Audit\AuditRecordNames;
use Illuminate\Database\Query\Expression;

/**
 * The names the audit trail gives the email addresses the mailing lists know (docs/design.md AUD-7): each is
 * named by the person whose email address it is, never by the address, which is a contact detail. An address
 * nobody holds as an email address has no name. Two statements for any number of addresses: the contact
 * points that hold them, and the people's names through their type's own registration.
 */
final readonly class MessageAddressNames
{
    /**
     * @param  AuditRecordNames  $names  The names of the people.
     */
    public function __construct(private AuditRecordNames $names) {}

    /**
     * The name of each address held by a person, by its public id.
     *
     * @param  list<MessageAddress>  $addresses  The addresses found.
     * @return array<string, string>
     */
    public function of(array $addresses): array
    {
        $points = ContactPoint::query()
            ->where('type', ContactPointType::Email)
            ->whereIn(new Expression('lower(value)'), array_map(static fn (MessageAddress $address): string => $address->address, $addresses))
            ->get(['person_id', 'value']);
        $holders = [];
        foreach ($points as $point) {
            $holders[mb_strtolower($point->value)] ??= $point->person_id;
        }
        $people = $this->names->namesByRowKey(Person::class, array_values($holders));
        $named = [];
        foreach ($addresses as $address) {
            $holder = $holders[$address->address] ?? null;
            if ($holder !== null && isset($people[$holder])) {
                $named[$address->public_id] = $people[$holder];
            }
        }

        return $named;
    }
}
