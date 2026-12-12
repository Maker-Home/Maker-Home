<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\Notifications\SequenceReceivers;
use App\Models\People\Person;
use App\Support\Notifications\NotificationSequence;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\PublicId;

/**
 * Who a sequence's steps tell, as a test says (docs/design.md NTF-4): the people the test names for each
 * record, each with their name as the one value; none for a record the test named nobody for, as a
 * record that is gone tells nobody; and a throw for a record the test says fails to be read, as a part's
 * receivers can.
 */
final class ScriptedSequenceReceivers implements SequenceReceivers
{
    /** @var array<string, list<Person>> The people told, by the record's public id. */
    public array $people = [];

    /** @var list<string> The public ids of the records whose reading throws. */
    public array $throwing = [];

    /**
     * The people the test named for the record.
     *
     * @param  NotificationSequence  $sequence  The sequence.
     * @param  PublicId  $subjectId  The record.
     * @return list<NotificationTarget>
     *
     * @throws \RuntimeException For a record the test says fails to be read.
     */
    #[\Override]
    public function getTargets(NotificationSequence $sequence, PublicId $subjectId): array
    {
        if (in_array($subjectId->value, $this->throwing, true)) {
            throw new \RuntimeException('The record could not be read.');
        }

        return array_map(static fn (Person $person): NotificationTarget => new NotificationTarget(Recipient::person($person), ['name' => $person->display_name]), $this->people[$subjectId->value] ?? []);
    }
}
