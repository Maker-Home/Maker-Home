<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Models\People\Person;
use App\Support\Audit\RecordGone;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The check every writer of the people part makes first, inside its transaction: that the people it
 * was handed still stand (docs/design.md MEM-14).
 *
 * A request may have loaded a person before a merge of that person committed. Each writer therefore
 * reads the person's row again under a lock and refuses to write about a record that was merged, so
 * nothing lands on a record nobody is any more, and the merge's own lock makes the writer wait until
 * the merge has ended and then see it. The person written about is held `FOR NO KEY UPDATE`, so two
 * writers of one person take turns, and the others named (who suspended, who saw an ID) `FOR SHARE`;
 * neither waits on a row that merely refers to the person. Rows are taken in row-key order, the order
 * a merge takes them in, so no two writers wait on each other. A writer asks for no stronger lock of a row
 * held here later in its transaction: a lock made stronger half way would wait on a row that only refers to
 * the person, while that row's writer waits on this one.
 */
final readonly class UnmergedPeople
{
    /**
     * @param  ConnectionResolverInterface  $connections  The connection whose transaction holds the locks. Its default connection is asked at each call.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * Lock the rows of the person written about and of the others named, and check every one stands.
     *
     * @param  Person  $subject  The person the write is about.
     * @param  Person  ...$others  Other people the write names.
     *
     * @throws \LogicException When no transaction is open, since the locks would end at once.
     * @throws RecordGone When one of them was merged into another person, or is not stored.
     */
    public function hold(Person $subject, Person ...$others): void
    {
        if ($this->connections->connection()->transactionLevel() < 1) {
            throw new \LogicException('The people a write is about are held inside its transaction.');
        }
        $modes = [];
        foreach ($others as $other) {
            $modes[$other->id] = 'for share';
        }
        $modes[$subject->id] = 'for no key update';
        ksort($modes);
        foreach ($modes as $id => $mode) {
            $row = $this->connections->connection()->table('people')->where('id', $id)->lock($mode)->first(['merged_into_person_id']);
            if ($row === null || $row->merged_into_person_id !== null) {
                throw new RecordGone('A person named in this write was merged into another record.');
            }
        }
    }

    /**
     * Hold the person written about as {@see hold()} does, for a writer that answers a person merged away as
     * not found rather than throwing.
     *
     * @param  Person  $subject  The person the write is about.
     * @return bool Whether they still stand; false where they were merged into another person or are not stored.
     *
     * @throws \LogicException When no transaction is open, since the lock would end at once.
     */
    public function stands(Person $subject): bool
    {
        try {
            $this->hold($subject);
        } catch (RecordGone) {
            return false;
        }

        return true;
    }
}
