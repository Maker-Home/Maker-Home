<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\NamedLock;
use App\Contracts\Recovery\OpenRecoveryCaseRequest;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Enums\Recovery\RecoveryCause;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryClosure;
use App\Models\Recovery\RecoveryHold;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\GraceExtensionWriter;
use App\Services\Payments\PaymentMethods;
use App\Services\Recovery\RecoveryCaseNotes;
use App\Services\Recovery\RecoveryClosures;
use App\Services\Recovery\RecoveryHolds;
use App\Services\Recovery\RecoveryReader;
use App\Support\ActedBy;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * The cases of failed payments of the sample set (docs/design.md PAY-22, PAY-23, PAY-26, PAY-35),
 * so the payments board has rows to show and the list Payments to recover has tasks, each at a step of
 * its own. The members in grace whose cases the admins follow pay without a saved card, and each case is
 * opened on the morning their unpaid term began, as the renewal that found nothing to charge opens it:
 * one came to the admins today; one holds three notes an admin logged, none a contact; one was held for
 * a promise to pay whose day has passed, and whose grace an admin then extended, with a reason; one is the
 * case of a member by the year, held for a promise and contacted before its day for a contact came; one is
 * at its last step, its grace ending within days.
 * The members who lapsed have cases too, ended with their memberships, opened as the load ends.
 *
 * So the reports of failed payments have rows for the month before this one, five members by the year
 * owe for shop materials taken on account, each with a case opened early that month with no saved method:
 * one paid after an admin logged a contact, one paid with nothing sent, one an admin closed unpaid, and two
 * still open. A case paid by a retry or after a message is left out: the load has no payment plugin to
 * retry through and sends no message.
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

    /**
     * The notes an admin logged on a case before the note of {@see CASES}, by roster number: each by the day
     * after the case opened, none a contact.
     */
    private const array EARLIER_NOTES = [
        40 => [1 => 'The card on file expired last month.', 2 => 'The member asked by email for the amount owed.'],
    ];

    /**
     * The cases of the month before this one, by roster number, in the whole set alone, each of a member
     * on file before that month begins, so that a first load finds them on the day their case opens as a
     * later load does: what the member owes for, in minor units; the day of that month its case opened; and
     * how it went: `contact` (an admin logs a contact two days on and the member pays three days later),
     * `paid` (paid two days on, with nothing sent), `closed` (an admin closes it unpaid ten days on), or
     * null (still open).
     */
    public const array PAST = [
        51 => ['amount' => 2500, 'opened' => 5, 'went' => 'contact'],
        52 => ['amount' => 1500, 'opened' => 5, 'went' => 'paid'],
        54 => ['amount' => 2000, 'opened' => 7, 'went' => null],
        55 => ['amount' => 1000, 'opened' => 9, 'went' => null],
        56 => ['amount' => 3000, 'opened' => 6, 'went' => 'closed'],
    ];

    /** What the members of those cases owe for. */
    private const string MATERIALS = 'Shop materials taken on account';

    /** What the admin's contact on the case paid after it says. */
    private const string PAST_CONTACT = 'Called the member, who paid at the front desk.';

    /** Why the admin closed the case left unpaid. */
    private const string CLOSED_REASON = 'The member returned the materials unused.';

    /** How many days on from a hold the member promised to pay. */
    private const int PROMISED_IN_DAYS = 3;

    /** How long a past month's case waits for its payer's payment-methods lock, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  RecoveryCaseRepository  $cases  Opens each case.
     * @param  RecoveryReader  $reader  Each case and where it stands.
     * @param  RecoveryCaseNotes  $notes  Writes the admin's notes.
     * @param  RecoveryHolds  $holds  Holds a case.
     * @param  LedgerReader  $ledger  What each unpaid line still owes.
     * @param  MembershipStatuses  $standings  The membership of a member found already.
     * @param  GraceExtensionWriter  $grace  Extends a membership's grace.
     * @param  Ledger  $money  Raises what the past month's cases are for, and takes their payments.
     * @param  RecoveryClosures  $closures  Closes the case left unpaid.
     * @param  ConnectionInterface  $database  The transaction a closing is made in.
     * @param  NamedLock  $locks  The payer's payment-methods lock, taken before a past month's invoice.
     */
    public function __construct(
        private RecoveryCaseRepository $cases,
        private RecoveryReader $reader,
        private RecoveryCaseNotes $notes,
        private RecoveryHolds $holds,
        private LedgerReader $ledger,
        private MembershipStatuses $standings,
        private GraceExtensionWriter $grace,
        private Ledger $money,
        private RecoveryClosures $closures,
        private ConnectionInterface $database,
        private NamedLock $locks,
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
        return 'recovery cases, with notes, holds and an extension of grace, and a month of cases before this one';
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
            foreach (self::EARLIER_NOTES[$sample->number] ?? [] as $after => $text) {
                $on = CarbonImmutable::parse($day)->addDays($after)->format('Y-m-d');
                $actions[] = new SampleAction($context->morningOf($on)->modify('+10 hours'), $this->key(), fn (): int => ($opened[$sample->number] ?? false) ? $this->follow($context, $sample, 'note', $on, $text) : 0);
            }
        }

        return [...$actions, ...$this->pastActions($context)];
    }

    /**
     * The cases of the month before this one, each opened at ten in the morning of its day, with what
     * came of each on its later day ({@see PAST}). Each is opened only where its invoice is not there, and
     * followed only where this load opened it.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    private function pastActions(SampleContext $context): array
    {
        $actions = [];
        /** @var \ArrayObject<int, RecoveryCase> $opened The cases this load opened, by roster number. */
        $opened = new \ArrayObject;
        $month = CarbonImmutable::parse($context->today())->startOfMonth()->subMonth();
        foreach (SampleRoster::of($context->size) as $sample) {
            $past = self::PAST[$sample->number] ?? null;
            if ($past === null) {
                continue;
            }
            $day = $month->addDays($past['opened'] - 1)->format('Y-m-d');
            $actions[] = new SampleAction($context->morningOf($day)->modify('+10 hours'), $this->key(), function () use ($context, $sample, $past, $day, $opened): int {
                $case = $this->openPast($context, $sample, $past['amount'], $day);
                if ($case === null) {
                    return 0;
                }
                $opened[$sample->number] = $case;

                return 2;
            });
            foreach (match ($past['went']) {
                'contact' => [2 => 'contact', 5 => 'pay'],
                'paid' => [2 => 'pay'],
                'closed' => [10 => 'close'],
                default => [],
            } as $after => $step) {
                $on = CarbonImmutable::parse($day)->addDays($after)->format('Y-m-d');
                $actions[] = new SampleAction($context->morningOf($on)->modify('+11 hours'), $this->key(), function () use ($context, $sample, $step, $on, $opened): int {
                    $case = $opened[$sample->number] ?? null;

                    return $case instanceof RecoveryCase ? $this->followPast($context, $case, $step, $on) : 0;
                });
            }
        }

        return $actions;
    }

    /**
     * Raise what a member of the month before owes for shop materials, due that day, and open its case as
     * one with no saved method; null where an earlier load raised it.
     *
     * @param  SampleContext  $context  The load.
     * @param  SamplePerson  $sample  The member.
     * @param  int  $amount  What they owe, in minor units.
     * @param  string  $day  The day it is raised and due, `Y-m-d`.
     *
     * @throws \LogicException When the invoice or the case is refused.
     * @throws \RuntimeException When another write of the payer's money holds their lock past the wait.
     */
    private function openPast(SampleContext $context, SamplePerson $sample, int $amount, string $day): ?RecoveryCase
    {
        $person = $context->people[$sample->number] ?? null;
        $originKey = 'sample:recovery:'.$sample->number;
        if (! $person instanceof Person || (new Invoice)->newQuery()->where('origin_key', $originKey)->exists()) {
            return null;
        }
        // The case asks its payer's payment-methods lock, which comes before the ledger lock the invoice
        // takes in the ledger's one order, so it is taken first, as a renewal that opens a case takes it.
        if (! $this->locks->acquireForTransaction(PaymentMethods::personLock($person->id), self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another write of a sample payer\'s money took too long.');
        }
        $forId = PublicId::fromBits(substr(hash('sha256', $originKey, true), 0, 16))->value;
        $invoice = $this->money->raise(new NewInvoice(
            $person,
            LedgerInvoiceType::ByHand,
            [new PricedLine(new DueItem(InvoiceLineType::Fee, $forId, self::MATERIALS, new Money($amount, $this->ledger->currency())))],
            $day,
            originKey: $originKey,
        ));
        if (! $invoice instanceof Invoice) {
            throw new \LogicException("A sample invoice was refused: {$invoice->devMessage}");
        }
        $lines = $this->ledger->linesOf($invoice);
        $caseId = $this->cases->open(new OpenRecoveryCaseRequest(InvoiceLineType::Fee, $forId, $person->public_id, array_map(static fn (InvoiceLine $line): string => $line->public_id, $lines), RecoveryCause::NoSavedMethod, null));
        $case = is_string($caseId) ? $this->reader->find($caseId) : null;
        if (! $case instanceof RecoveryCase) {
            throw new \LogicException('A sample case of the month before was not opened.');
        }

        return $case;
    }

    /**
     * One later step of a case of the month before: an admin's contact, the member's payment at the front
     * desk, or an admin's closing.
     *
     * @param  SampleContext  $context  The load.
     * @param  RecoveryCase  $case  The case.
     * @param  string  $step  `contact`, `pay` or `close`.
     * @param  string  $on  The day it is taken, `Y-m-d`.
     * @return int How many records it made.
     *
     * @throws \LogicException When the payment or the closing is refused.
     */
    private function followPast(SampleContext $context, RecoveryCase $case, string $step, string $on): int
    {
        $admin = ActedBy::person($context->admin());
        if ($step === 'contact') {
            $this->notes->add($case, $admin, self::PAST_CONTACT, true);

            return 1;
        }
        if ($step === 'close') {
            $closed = $this->database->transaction(fn (): RecoveryClosure|Refusal => $this->closures->close($case, $admin, self::CLOSED_REASON));
            if (! $closed instanceof RecoveryClosure) {
                throw new \LogicException("A sample closing was refused: {$closed->devMessage}");
            }

            return 1;
        }
        $made = 0;
        foreach ($this->reader->linesOf($case) as $line) {
            $invoice = (new Invoice)->newQuery()->whereKey($line->invoice_id)->firstOrFail();
            $owed = $this->ledger->view($invoice)->owed();
            if ($owed <= 0) {
                continue;
            }
            $paid = $this->money->recordOutsidePayment($invoice, new Money($owed, $this->ledger->currency()), LedgerOutsideMethod::Cash, $on, SampleSetWords::REASONS['cash'], $admin);
            if ($paid instanceof Refusal) {
                throw new \LogicException("A sample payment was refused: {$paid->devMessage}");
            }
            $made++;
        }

        return $made;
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
     * @param  ?string  $text  What a note says; null for the words of its step.
     * @return int How many records it made.
     *
     * @throws \LogicException When the hold or the extension is refused.
     */
    private function follow(SampleContext $context, SamplePerson $sample, string $step, string $on, ?string $text = null): int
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
        $this->notes->add($case, ActedBy::person($context->admin()), $text ?? ($step === 'contact' ? self::CONTACT : SampleSetWords::REASONS['caseNote']), $step === 'contact');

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

        return $person === null ? null : ($context->memberships[$sample->number] ?? $this->standings->getStatusAt($person, $context->now)->membership);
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

        return is_string($this->cases->open(new OpenRecoveryCaseRequest(InvoiceLineType::MembershipTerm, $membership->public_id, $payer->public_id, array_map(static fn (InvoiceLine $line): string => $line->public_id, $owing), RecoveryCause::NoSavedMethod, null)));
    }
}
