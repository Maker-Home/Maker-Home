<?php

declare(strict_types=1);

namespace App\Support\Recovery;

use App\Enums\Recovery\RecoveryCaseStanding;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryClosure;
use App\Models\Recovery\RecoveryHold;
use App\Services\Recovery\RecoveryReader;

/**
 * A case of a failed payment as it stands now (docs/design.md PAY-22, PAY-26), every figure worked out
 * from the rows when it was read ({@see RecoveryReader}): its payer, where it stands, each of its lines
 * with its invoice and what it still owes, the charges that tried to pay them, the hold in force,
 * its closing, the day its next retry is due, what its first line says and the day that line was due.
 */
final readonly class RecoveryCaseView
{
    /**
     * @param  RecoveryCase  $case  The case.
     * @param  Person  $payer  Who pays for the thing.
     * @param  RecoveryCaseStanding  $standing  Where it stands.
     * @param  list<RecoveryCaseLineView>  $lines  Its lines, in the order they were added.
     * @param  list<Charge>  $charges  The charge that failed and every charge since that pays its lines, the oldest first.
     * @param  ?RecoveryHold  $hold  The hold in force: not released, and its day not passed; null for none.
     * @param  ?RecoveryClosure  $closure  Its closing; null while an admin has not closed it.
     * @param  ?string  $nextRetryOn  The day the next retry is due, `Y-m-d`; null where none is to come.
     * @param  string  $currency  The currency of its lines.
     * @param  string  $words  What its first line says, which names what is affected.
     * @param  string  $dueOn  The day its first line was due, `Y-m-d`, which the days overdue are counted from; the day it opened for a case with no line.
     */
    public function __construct(
        public RecoveryCase $case,
        public Person $payer,
        public RecoveryCaseStanding $standing,
        public array $lines,
        public array $charges,
        public ?RecoveryHold $hold,
        public ?RecoveryClosure $closure,
        public ?string $nextRetryOn,
        public string $currency,
        public string $words,
        public string $dueOn,
    ) {}

    /**
     * What its lines still owe together, in minor units.
     */
    public function owed(): int
    {
        return array_sum(array_map(static fn (RecoveryCaseLineView $line): int => $line->owed, $this->lines));
    }
}
