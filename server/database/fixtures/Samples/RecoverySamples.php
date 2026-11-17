<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Recovery\RecoveryCases;
use App\Contracts\Recovery\RecoveryOpening;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Recovery\RecoveryCause;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryCaseNote;
use App\Services\Ledger\LedgerReader;
use App\Services\Recovery\RecoveryCaseNotes;
use App\Services\Recovery\RecoveryHolds;
use App\Services\Recovery\RecoveryReader;

/**
 * The cases of failed payments of the sample set (docs/design.md PAY-22, PAY-26, PAY-35): one for each
 * member whose dues the set left unpaid and who pays without a saved card, so the payments board has rows
 * to show: the member by the year in grace, whose case is open, and the members who lapsed, whose cases
 * have ended with their memberships. An admin has logged a contact on the open case and holds it for a
 * promise to pay a few days on.
 *
 * Opened as the load ends, at the real now, so a case is never retried by a card saved earlier in the
 * load. A load makes what is not there: a membership that has a case keeps it, and a note or a hold
 * already written is not written again.
 */
final readonly class RecoverySamples implements SampleChapter
{
    /** What the admin's note on the open case says. */
    private const string CONTACT = 'Called the member, who will pay on payday.';

    /** Why the admin holds the open case. */
    private const string PROMISE = 'Promised to pay on payday.';

    /** How many days on the member promised to pay. */
    private const int PROMISED_IN_DAYS = 5;

    /**
     * @param  RecoveryCases  $cases  Opens each case.
     * @param  RecoveryReader  $reader  Each case's notes and hold.
     * @param  RecoveryCaseNotes  $notes  Writes the admin's note.
     * @param  RecoveryHolds  $holds  Holds the open case.
     * @param  LedgerReader  $ledger  What each unpaid line still owes.
     */
    public function __construct(
        private RecoveryCases $cases,
        private RecoveryReader $reader,
        private RecoveryCaseNotes $notes,
        private RecoveryHolds $holds,
        private LedgerReader $ledger,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'recovery';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'recovery cases of the members behind on their dues, with a contact logged and a hold';
    }

    /**
     * Nothing at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Open a case for each member behind on dues who pays without a saved card, and follow the open one
     * through, at the real now.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $made = 0;
        foreach (SampleRoster::of($context->size) as $sample) {
            $person = $context->people[$sample->number] ?? null;
            $membership = $context->memberships[$sample->number] ?? null;
            $yearlyInGrace = $sample->standing === SamplePerson::GRACE && (SampleSetWords::PLANS[(string) $sample->planKey][2] ?? null) === 'yearly';
            if (! $person instanceof Person || ! $membership instanceof Membership || ! ($yearlyInGrace || $sample->standing === SamplePerson::LAPSED)) {
                continue;
            }
            $case = (new RecoveryCase)->newQuery()->where('type', InvoiceLineType::MembershipTerm->value)->where('for_record', $membership->public_id)->orderByDesc('id')->first();
            if ($case === null) {
                $case = $this->open($person, $membership);
                if ($case === null) {
                    continue;
                }
                $made++;
            }
            if ($yearlyInGrace && $context->admin !== null && $this->reader->standing($case)->isOpen()) {
                $made += $this->followThrough($context, $case, $context->admin);
            }
        }

        return $made;
    }

    /**
     * Open the case of a membership's unpaid dues; null where nothing of it is owed.
     *
     * @param  Person  $payer  Who pays the dues.
     * @param  Membership  $membership  The membership.
     */
    private function open(Person $payer, Membership $membership): ?RecoveryCase
    {
        $lines = array_values((new InvoiceLine)->newQuery()->where('type', InvoiceLineType::MembershipTerm->value)->where('for_record', $membership->public_id)
            ->whereIn('invoice_id', (new Invoice)->newQuery()->where('payer_person_id', $payer->id)->select('id'))->orderBy('id')->get()->all());
        $owed = $this->ledger->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
        $owing = array_values(array_filter($lines, static fn (InvoiceLine $line): bool => ($owed[$line->id] ?? null)?->owed() > 0));
        if ($owing === []) {
            return null;
        }
        $caseId = $this->cases->open(new RecoveryOpening(InvoiceLineType::MembershipTerm, $membership->public_id, $payer->public_id, array_map(static fn (InvoiceLine $line): string => $line->public_id, $owing), RecoveryCause::NoSavedMethod, null));

        return is_string($caseId) ? $this->reader->find($caseId) : null;
    }

    /**
     * Log the admin's contact on the open case, and hold it for the member's promise, each once.
     *
     * @param  SampleContext  $context  The load.
     * @param  RecoveryCase  $case  The case, open.
     * @param  Person  $admin  The sample admin.
     * @return int How many records it made.
     */
    private function followThrough(SampleContext $context, RecoveryCase $case, Person $admin): int
    {
        $made = 0;
        if (! (new RecoveryCaseNote)->newQuery()->where('recovery_case_id', $case->id)->where('words', self::CONTACT)->exists()) {
            $this->notes->add($case, $admin, self::CONTACT, true);
            $made++;
        }
        $promised = (new \DateTimeImmutable($context->today()))->modify('+'.self::PROMISED_IN_DAYS.' days')->format('Y-m-d');
        if ($this->reader->liveHoldOf($case) === null) {
            $this->holds->hold($case, $admin, self::PROMISE, $promised);
            $made++;
        }

        return $made;
    }
}
