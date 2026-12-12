<?php

declare(strict_types=1);

namespace App\Services\MailingLists;

use App\Contracts\PathRecordResolver;
use App\Models\MailingLists\MailingList;
use App\Models\People\Person;
use App\Support\MailingLists\PersonMailingList;

/**
 * Resolves `mailingListId` in a path (docs/design.md SEC-10, MSG-3, MSG-5): a mailing list by its public id,
 * retired or not. After a person in the path it is that list as the person has it, a record of theirs, so
 * a person reaches their own choice of it and nobody else's. Whether the caller may reach it is the
 * permission function's, asked next.
 */
final readonly class MailingListPathResolver implements PathRecordResolver
{
    /**
     * @param  MailingListRepository  $lists  The lists.
     */
    public function __construct(private MailingListRepository $lists) {}

    /**
     * The list an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The person, where one comes before it in the path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): MailingList|PersonMailingList|null
    {
        $list = $this->lists->find($value);
        $person = $resolvedBefore['personId'] ?? null;

        return $list === null || ! $person instanceof Person ? $list : new PersonMailingList($person, $list);
    }

    /**
     * None: it reads the record before it only to join its own to it, so its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
