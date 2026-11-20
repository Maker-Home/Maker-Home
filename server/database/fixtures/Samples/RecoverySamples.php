<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\Recovery\RecoveryCases;
use App\Contracts\Recovery\RecoveryOpening;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Recovery\RecoveryCause;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryHold;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\GraceExtensionWriter;
use App\Services\Recovery\RecoveryCaseNotes;
use App\Services\Recovery\RecoveryHolds;
use App\Services\Recovery\RecoveryReader;
use App\Support\ActedBy;
use Carbon\CarbonImmutable;

/**
 * The cases of failed payments of the sample set (docs/design.md PAY-22, PAY-23, PAY-26, PAY-35),
 * so the payments board has rows to show and the queue Payments to recover has items, each at a step of
 * its own. The members in grace whose cases the admins follow pay without a saved card, and each case is
 * opened on the morning their unpaid term began, as the renewal that found nothing to charge opens it:
 * one came to the admins today; one holds a note an admin logged that is not a contact; one was held for
 * a promise to pay whose day has passed, and whose grace an admin then extended, with a reason; one is the
 * case of a member by the year, held for a promise and contacted before its day for a contact came; one is
 * at its last step, its grace ending within days.
 * The members who lapsed have cases too, ended with their memberships, opened as the load ends.
 *
 * A load makes what is not there: a membership with a case open on that morning keeps it, and the notes
 * and the hold are written only on a case this load opened, so a second load on the same day adds
 * nothing; a member brought back into grace by a later load has a new case for the new term.
 */
final readonly class RecoverySamples implements SampleChapter
{
    /** What the admin's contact on the case of the member by the year says. */
    private const string CONTACT = 'Called the member, who will pay on payday.';

    /** Why the admin extended the grace of the member whose case was held. */
    private const string GRACE_REASON = 'Between jobs; will pay when the first paycheck clears.';

    /** How many days on from the day its case opened the extended grace runs. */
    private const int GRACE_EXTENDED_TO_DAY = 30;

    /**
     * The cases the admins follow, by roster number: on which day after it opened an admin logged a note
     * that is not a contact, logged a contact, held it for a promise to pay a few days on, and extended the
     * membership's grace; null for none. Each member pays without a saved card.
     */
    public const array CASES = [
        39 => ['note' => null, 'contact' => null, 'hold' => null, 'grace' => null],
        40 => ['note' => 3, 'contact' => null, 'hold' => null, 'grace' => null],
        38 => ['note' => null, 'contact' => null, 'hold' => 2, 'grace' => 6],
        65 => ['note' => null, 'contact' => 1, 'hold' => 1, 'grace' => null],
        70 => ['note' => null, 'contact' => null, 'hold' => null, 'grace' => null],
    ];

    /** How many days on from a hold the member promised to pay. */
    private const int PROMISED_IN_DAYS = 3;

    /**
     * @param  RecoveryCases  $cases  Opens each case.
     * @param  RecoveryReader  $reader  Each case and where it stands.
     * @param  RecoveryCaseNotes  $notes  Writes the admin's notes.
     * @param  RecoveryHolds  $holds  Holds a case.
     * @param  LedgerReader  $ledger  What each unpaid line still owes.
     * @param  MembershipStandings  $standings  The membership of a member found already.
     * @param  GraceExtensionWriter  $grace  Extends a membership's grace.
     */
    public function __construct(
        private RecoveryCases $cases,
        private RecoveryReader $reader,
        private RecoveryCaseNotes $notes,
        private RecoveryHolds $holds,
        private LedgerReader $ledger,
        private MembershipStandings $standings,
        private GraceExtensionWriter $grace,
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
        return 'recovery cases, with notes, holds and an extension of grace';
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
     * The cases the admins follow, each opened on the morning its member's unpaid term began, an hour
     * after it was invoiced, with its notes and hold on their days.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        $actions = [];
        $opened = new \ArrayObject(array_map(static fn (array $steps): bool => false, self::CASES));
        foreach (SampleRoster::of($context->size) as $sample) {
            $steps = self::CASES[$sample->number] ?? null;
            if ($steps === null) {
                continue;
            }
            $day = CarbonImmutable::parse($context->today())->subDays($sample->phase)->format('Y-m-d');
            $actions[] = new SampleAction($context->morningOf($day)->modify('+1 hour'), $this->key(), function () use ($context, $sample, $opened): int {
                if (! $this->open($context, $sample)) {
                    return 0;
                }
                $opened[$sample->number] = true;

                return 1;
            });
            foreach ($steps as $step => $after) {
                if ($after === null) {
                    continue;
                }
                $on = CarbonImmutable::parse($day)->addDays($after)->format('Y-m-d');
                $actions[] = new SampleAction($context->morningOf($on)->modify('+10 hours'), $this->key(), fn (): int => ($opened[$sample->number] ?? false) ? $this->follow($context, $sample, $step, $on) : 0);
            }
        }

        return $actions;
    }

    /**
     * Open a case for each member who lapsed that this load makes, at the real now: one that ends with
     * the membership.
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
            if (! $person instanceof Person || ! $membership instanceof Membership || $sample->standing !== SamplePerson::LAPSED) {
                continue;
            }
            $has = (new RecoveryCase)->newQuery()->where('type', InvoiceLineType::MembershipTerm->value)->where('for_record', $membership->public_id)->exists();
            if (! $has && $this->openFor($person, $membership)) {
                $made++;
            }
        }

        return $made;
    }

    /**
     * Open the case of a member's unpaid dues at the moment the walk is at, where none is open.
     *
     * @param  SampleContext  $context  The load.
     * @param  SamplePerson  $sample  The member.
     * @return bool Whether a case was opened.
     */
    private function open(SampleContext $context, SamplePerson $sample): bool
    {
        $person = $context->people[$sample->number] ?? null;
        $membership = $this->membershipOf($context, $sample);
        if ($person === null || $membership === null || $this->reader->openCaseFor(InvoiceLineType::MembershipTerm, $membership->public_id) !== null) {
            return false;
        }

        return $this->openFor($person, $membership);
    }

    /**
     * One step an admin took on a member's open case: a note, a contact, a hold or an extension of the
     * membership's grace.
     *
     * @param  SampleContext  $context  The load.
     * @param  SamplePerson  $sample  The member.
     * @param  string  $step  `note`, `contact`, `hold` or `grace`.
     * @param  string  $on  The day it is taken, `Y-m-d`.
     * @return int How many records it made.
     *
     * @throws \LogicException When the hold or the extension is refused.
     */
    private function follow(SampleContext $context, SamplePerson $sample, string $step, string $on): int
    {
        $membership = $this->membershipOf($context, $sample);
        $case = $membership === null ? null : $this->reader->openCaseFor(InvoiceLineType::MembershipTerm, $membership->public_id);
        if ($membership === null || $case === null) {
            return 0;
        }
        if ($step === 'hold') {
            $hold = $this->holds->hold($case, ActedBy::person($context->admin()), SampleSetWords::REASONS['caseHold'], CarbonImmutable::parse($on)->addDays(self::PROMISED_IN_DAYS)->format('Y-m-d'));
            if (! $hold instanceof RecoveryHold) {
                throw new \LogicException("A sample hold was refused: {$hold->devMessage}");
            }

            return 1;
        }
        if ($step === 'grace') {
            $until = CarbonImmutable::parse($case->opened_on)->addDays(self::GRACE_EXTENDED_TO_DAY)->format('Y-m-d');
            $extended = $this->grace->extend($membership, ActedBy::person($context->admin()), $until, self::GRACE_REASON);
            if (! $extended instanceof GraceExtension) {
                throw new \LogicException("A sample extension of grace was refused: {$extended->devMessage}");
            }

            return 1;
        }
        $this->notes->add($case, ActedBy::person($context->admin()), $step === 'contact' ? self::CONTACT : SampleSetWords::REASONS['caseNote'], $step === 'contact');

        return 1;
    }

    /**
     * The membership a member pays: the one this load opened, or the one their standing comes from.
     *
     * @param  SampleContext  $context  The load.
     * @param  SamplePerson  $sample  The member.
     */
    private function membershipOf(SampleContext $context, SamplePerson $sample): ?Membership
    {
        $person = $context->people[$sample->number] ?? null;

        return $person === null ? null : ($context->memberships[$sample->number] ?? $this->standings->personAt($person, $context->now)->membership);
    }

    /**
     * Open the case of a membership's unpaid dues, as a renewal that found no saved method does.
     *
     * @param  Person  $payer  Who pays the dues.
     * @param  Membership  $membership  The membership.
     * @return bool Whether a case was opened; false where nothing of it is owed.
     */
    private function openFor(Person $payer, Membership $membership): bool
    {
        $lines = array_values((new InvoiceLine)->newQuery()->where('type', InvoiceLineType::MembershipTerm->value)->where('for_record', $membership->public_id)
            ->whereIn('invoice_id', (new Invoice)->newQuery()->where('payer_person_id', $payer->id)->select('id'))->orderBy('id')->get()->all());
        $owed = $this->ledger->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
        $owing = array_values(array_filter($lines, static fn (InvoiceLine $line): bool => ($owed[$line->id] ?? null)?->owed() > 0));
        if ($owing === []) {
            return false;
        }

        return is_string($this->cases->open(new RecoveryOpening(InvoiceLineType::MembershipTerm, $membership->public_id, $payer->public_id, array_map(static fn (InvoiceLine $line): string => $line->public_id, $owing), RecoveryCause::NoSavedMethod, null)));
    }
}
