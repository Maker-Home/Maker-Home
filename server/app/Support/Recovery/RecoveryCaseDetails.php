<?php

declare(strict_types=1);

namespace App\Support\Recovery;

use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryClosure;
use App\Models\Recovery\RecoveryHold;
use App\Services\Recovery\RecoveryReader;

/**
 * What where one case stands is worked out from (docs/design.md PAY-22, P6), read by
 * {@see RecoveryReader} for many cases at once, now or as it stood at a moment (REP-2): its lines and what
 * each still owes, whether every one is void, the charges that tried to pay them, its hold not yet
 * released, its closing, which of its retries the schedule ordered, whether a line of it has ended and
 * whether the membership it is for has ended, all as at the moment it is read at. Nothing here is stored
 * about the case itself.
 */
final readonly class RecoveryCaseDetails
{
    /**
     * @param  RecoveryCase  $case  The case.
     * @param  list<InvoiceLine>  $lines  Its lines, in the order they were added.
     * @param  array<int, int>  $owed  What each line still owes, in minor units, by the line's row key.
     * @param  bool  $allVoid  Whether every one of its lines is void; false for a case with none.
     * @param  list<Charge>  $charges  The charge that failed and every charge since that pays one of its lines, the oldest first.
     * @param  ?RecoveryHold  $unreleasedHold  Its hold not yet released, in force or past its day; null for none.
     * @param  ?RecoveryClosure  $closure  Its closing; null where no admin closed it.
     * @param  list<string>  $triedKeys  The origin keys of the schedule's retries of it that were ordered.
     * @param  bool  $lineEnded  Whether the term of a line of it has ended, as the one decider says, read for every case at once; asked only of a case that still owes, and false for any other.
     * @param  bool  $membershipEnded  Whether the membership it is for was lapsed or ended at the moment, by its own standing then; asked only of a case of a membership that still owes, and false for any other.
     * @param  \DateTimeImmutable  $at  The moment it is read at: now, or a moment before.
     */
    public function __construct(
        public RecoveryCase $case,
        public array $lines,
        public array $owed,
        public bool $allVoid,
        public array $charges,
        public ?RecoveryHold $unreleasedHold,
        public ?RecoveryClosure $closure,
        public array $triedKeys,
        public bool $lineEnded,
        public bool $membershipEnded,
        public \DateTimeImmutable $at,
    ) {}

    /**
     * What its lines still owe together, in minor units.
     */
    public function owedTogether(): int
    {
        return array_sum($this->owed);
    }
}
