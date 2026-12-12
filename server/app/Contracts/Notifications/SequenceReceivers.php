<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\Support\Notifications\NotificationSequence;
use App\Support\Notifications\NotificationTarget;
use App\Support\PublicId;

/**
 * Who a step of a sequence tells about its record, and with what values (docs/design.md NTF-4, PAY-23,
 * PAY-28): named by a {@see NotificationSequence}, made by the container when a step is due, so it takes
 * its collaborators by its constructor. It reads the record as it stands now, and writes nothing. The
 * values carry what the step's reason check reads to say whether the step should still go.
 */
interface SequenceReceivers
{
    /**
     * The recipients of the sequence's steps about one record now; none when the record is gone.
     *
     * @param  NotificationSequence  $sequence  The sequence.
     * @param  PublicId  $subjectId  The public id of the record the sequence is about.
     * @return list<NotificationTarget>
     */
    public function getTargets(NotificationSequence $sequence, PublicId $subjectId): array;
}
