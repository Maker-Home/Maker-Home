<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Memberships\Memberships;
use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\SettingsReader;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\Standing;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Enums\Recovery\RecoveryCause;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryCaseLine;
use App\Models\Recovery\RecoveryClosure;
use App\Models\Recovery\RecoveryHold;
use App\Services\Billing\EndedTerms;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Ledger\PresentPayer;
use App\Support\Memberships\MembershipFacts;
use App\Support\Recovery\RecoveryCaseFacts;
use App\Support\Recovery\RecoveryCaseLineView;
use App\Support\Recovery\RecoveryCaseView;
use App\Support\Recovery\RecoveryRetryKeys;
use App\Support\Recovery\RecoverySettings;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The one reader of the cases of failed payments and the one answer to where each stands (docs/design.md
 * PAY-21, PAY-22, PAY-26, P6). Nothing about where a case stands is stored but an admin's closing: it is
 * worked out here, when asked, from the case's lines, the charges that pay them, a hold and a closing.
 *
 * In this order: a case an admin closed has ended; one whose lines owe nothing is recovered; one for a
 * membership that has ended, by the membership's own standing, has ended with something owed; one an
 * admin holds, or whose day for a personal contact has come, is with the admins; one with a charge under
 * way, or whose latest failure may work later with a retry still to come, is retrying; any other waits on
 * the member. A failure that may work later is "try again later" and the payment company's fault; "will
 * never work" and "the payer must act" are retried by nothing but a new saved method (PAY-21, R183). A hold
 * counts while it is in force: not released, and its day, where it has one, not passed (PAY-26).
 *
 * What where a case stands is worked out from is read for many cases at once ({@see factsOf()}), in a
 * fixed number of statements, so a list of cases costs what a few do; only whether what a case is for has
 * ended is asked of each open case alone, of the one decider of an ended term.
 */
final readonly class RecoveryReader
{
    /** The states of a charge with no outcome yet. */
    private const array UNDER_WAY = [PaymentsChargeState::Ordered, PaymentsChargeState::Sending, PaymentsChargeState::Pending];

    /**
     * @param  LedgerReader  $ledger  What each line still owes, and the currency.
     * @param  Memberships  $memberships  The membership a case is for.
     * @param  MembershipStandings  $standings  Whether that membership has ended.
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     * @param  SettingsReader  $settings  The retry days and the day for a personal contact.
     * @param  CursorPager  $pager  Pages a person's cases.
     * @param  EndedTerms  $endedTerms  Whether what a line of a case is for has ended.
     */
    public function __construct(
        private LedgerReader $ledger,
        private Memberships $memberships,
        private MembershipStandings $standings,
        private MembershipDays $days,
        private SettingsReader $settings,
        private CursorPager $pager,
        private EndedTerms $endedTerms,
    ) {}

    /**
     * A case by its public id; null where none has it.
     *
     * @param  string  $publicId  The case's public id.
     */
    public function find(string $publicId): ?RecoveryCase
    {
        return preg_match('/^[0-9A-Za-z]{22}$/', $publicId) === 1 ? RecoveryCase::query()->where('public_id', $publicId)->first() : null;
    }

    /**
     * A hold by its public id; null where none has it.
     *
     * @param  string  $publicId  The hold's public id.
     */
    public function hold(string $publicId): ?RecoveryHold
    {
        return preg_match('/^[0-9A-Za-z]{22}$/', $publicId) === 1 ? RecoveryHold::query()->where('public_id', $publicId)->first() : null;
    }

    /**
     * The case a hold is on.
     *
     * @param  RecoveryHold  $hold  The hold.
     */
    public function caseOfHold(RecoveryHold $hold): RecoveryCase
    {
        return RecoveryCase::query()->whereKey($hold->recovery_case_id)->firstOrFail();
    }

    /**
     * Who pays for what a case is about now: the household's present payer for a case of a household's
     * membership, the payer it was opened for otherwise ({@see PresentPayer}). So the reminders, the
     * case's link and its retries follow a change of the household's payer, and a link sent to the former
     * payer no longer goes to whom the case goes to (D218).
     *
     * @param  RecoveryCase  $case  The case.
     */
    public function payerOf(RecoveryCase $case): Person
    {
        return Person::query()->whereKey($case->presentPayerKey())->firstOrFail();
    }

    /**
     * Who pays for what each of some cases is about now ({@see payerOf()}), read for them all in two
     * statements.
     *
     * @param  list<RecoveryCase>  $cases  The cases.
     * @return array<int, Person> By each case's row key.
     *
     * @throws \LogicException When a payer is not on file, which a reference to a person never allows.
     */
    public function payersOf(array $cases): array
    {
        if ($cases === []) {
            return [];
        }
        $present = [];
        foreach (RecoveryCase::query()->whereIn('id', array_map(static fn (RecoveryCase $case): int => $case->id, $cases))->selectRaw('id, '.PresentPayer::ofCase().' as present_payer')->toBase()->get() as $row) {
            if (is_numeric($row->present_payer)) {
                $present[(int) $row->id] = (int) $row->present_payer;
            }
        }
        $payerKeys = [];
        foreach ($cases as $case) {
            $payerKeys[$case->id] = $present[$case->id] ?? $case->payer_person_id;
        }
        $people = Person::query()->whereIn('id', array_values(array_unique($payerKeys)))->get()->keyBy('id')->all();
        $payers = [];
        foreach ($cases as $case) {
            $payer = $people[$payerKeys[$case->id]] ?? null;
            if (! $payer instanceof Person) {
                throw new \LogicException('A case\'s payer is on file.');
            }
            $payers[$case->id] = $payer;
        }

        return $payers;
    }

    /**
     * Who pays for what a case is about now, read under a shared lock of its household's row, so a change
     * of the household's payer and a write that relies on who pays never overlap: one waits for the other
     * to end. Called inside the write's transaction.
     *
     * @param  RecoveryCase  $case  The case.
     */
    public function lockedPayerOf(RecoveryCase $case): Person
    {
        $household = RecoveryCase::query()->whereKey($case->id)->selectRaw(PresentPayer::householdOfCase().' as household_id')->value('household_id');
        if (is_numeric($household)) {
            Household::query()->whereKey((int) $household)->sharedLock()->first();
        }

        return $this->payerOf($case);
    }

    /**
     * The lines a case is about, in the order they were added.
     *
     * @param  RecoveryCase  $case  The case.
     * @return list<InvoiceLine>
     */
    public function linesOf(RecoveryCase $case): array
    {
        $keys = RecoveryCaseLine::query()->where('recovery_case_id', $case->id)->orderBy('id')->pluck('invoice_line_id')->all();
        $lines = InvoiceLine::query()->whereIn('id', $keys)->get()->keyBy('id');
        $ordered = [];
        foreach ($keys as $key) {
            $line = $lines->get($key);
            if ($line instanceof InvoiceLine) {
                $ordered[] = $line;
            }
        }

        return $ordered;
    }

    /**
     * The charge that failed and every charge since that pays one of the case's lines, the oldest first:
     * its retries, a payment from its link, a charge an admin ordered.
     *
     * @param  RecoveryCase  $case  The case.
     * @return list<Charge>
     */
    public function chargesOf(RecoveryCase $case): array
    {
        $query = Charge::query()
            ->whereIn('id', ChargeLine::query()->whereIn('invoice_line_id', RecoveryCaseLine::query()->where('recovery_case_id', $case->id)->select('invoice_line_id'))->select('charge_id'));
        if ($case->failed_charge_id !== null) {
            $query->where('id', '>=', $case->failed_charge_id);
        } else {
            $query->where('ordered_at', '>=', $case->opened_at);
        }

        return array_values($query->orderBy('id')->get()->all());
    }

    /**
     * The hold of a case in force now; null for none.
     *
     * @param  RecoveryCase  $case  The case.
     */
    public function liveHoldOf(RecoveryCase $case): ?RecoveryHold
    {
        return $this->inForce($this->unreleasedHoldOf($case));
    }

    /**
     * The hold of a case not yet released, in force or past its day; null for none. A case has at most one.
     *
     * @param  RecoveryCase  $case  The case.
     */
    public function unreleasedHoldOf(RecoveryCase $case): ?RecoveryHold
    {
        return RecoveryHold::query()->where('recovery_case_id', $case->id)->whereNull('released_at')->first();
    }

    /**
     * A hold that is not released, where it is in force today: it has no day, or its day has not passed.
     * The one answer to whether a hold holds (PAY-26).
     *
     * @param  ?RecoveryHold  $hold  The hold not yet released; null for none.
     */
    public function inForce(?RecoveryHold $hold): ?RecoveryHold
    {
        if ($hold === null || $hold->released_at !== null) {
            return null;
        }

        return $hold->expected_payment_on === null || $hold->expected_payment_on >= $this->days->today() ? $hold : null;
    }

    /**
     * Whether a hold that is not released has passed its day, so its case's sequence starts again (PAY-26).
     *
     * @param  RecoveryHold  $hold  The hold.
     */
    public function pastItsDay(RecoveryHold $hold): bool
    {
        return $hold->released_at === null && $hold->expected_payment_on !== null && $hold->expected_payment_on < $this->days->today();
    }

    /**
     * The closing of a case; null where no admin closed it.
     *
     * @param  RecoveryCase  $case  The case.
     */
    public function closureOf(RecoveryCase $case): ?RecoveryClosure
    {
        return RecoveryClosure::query()->where('recovery_case_id', $case->id)->first();
    }

    /**
     * What each of a case's lines still owes, in minor units, by the line's row key.
     *
     * @param  list<InvoiceLine>  $lines  The case's lines.
     * @return array<int, int>
     */
    public function owedOf(array $lines): array
    {
        $figures = $this->ledger->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
        $owed = [];
        foreach ($lines as $line) {
            $owed[$line->id] = isset($figures[$line->id]) ? $figures[$line->id]->owed() : 0;
        }

        return $owed;
    }

    /**
     * What where each of some cases stands is worked out from, read for them all at once in a fixed number
     * of statements: their lines, what each owes and whether it is void, the charges that pay them, their
     * holds not yet released, their closings, and which of the schedule's retries were ordered. Whether a
     * line has ended is asked only of the lines of cases that still owe: open, not void, owing something.
     *
     * @param  list<RecoveryCase>  $cases  The cases.
     * @return array<int, RecoveryCaseFacts> By each case's row key.
     */
    public function factsOf(array $cases): array
    {
        if ($cases === []) {
            return [];
        }
        $caseKeys = array_map(static fn (RecoveryCase $case): int => $case->id, $cases);
        $lineKeysOf = [];
        foreach (RecoveryCaseLine::query()->whereIn('recovery_case_id', $caseKeys)->orderBy('id')->get(['recovery_case_id', 'invoice_line_id']) as $row) {
            $lineKeysOf[$row->recovery_case_id][] = $row->invoice_line_id;
        }
        $lineKeys = array_values(array_unique(array_merge([], ...array_values($lineKeysOf))));
        $lines = $lineKeys === [] ? [] : InvoiceLine::query()->whereIn('id', $lineKeys)->get()->keyBy('id')->all();
        $figures = $lineKeys === [] ? [] : $this->ledger->figures($lineKeys);
        $chargeKeysOfLine = [];
        $charges = [];
        if ($lineKeys !== []) {
            foreach (ChargeLine::query()->whereIn('invoice_line_id', $lineKeys)->get(['charge_id', 'invoice_line_id']) as $row) {
                $chargeKeysOfLine[$row->invoice_line_id][] = $row->charge_id;
            }
            $chargeKeys = array_values(array_unique(array_merge([], ...array_values($chargeKeysOfLine))));
            $charges = $chargeKeys === [] ? [] : Charge::query()->whereIn('id', $chargeKeys)->orderBy('id')->get()->keyBy('id')->all();
        }
        $holds = RecoveryHold::query()->whereIn('recovery_case_id', $caseKeys)->whereNull('released_at')->get()->keyBy('recovery_case_id')->all();
        $closures = RecoveryClosure::query()->whereIn('recovery_case_id', $caseKeys)->get()->keyBy('recovery_case_id')->all();
        $retryKeysOf = [];
        foreach ($cases as $case) {
            $retryKeysOf[$case->id] = array_map(static fn (int $day): string => RecoveryRetryKeys::onDay($case->public_id, $day), $this->retryDays());
        }
        $retryKeys = array_merge([], ...array_values($retryKeysOf));
        $tried = $retryKeys === [] ? [] : array_map(strval(...), Charge::query()->whereIn('origin_key', $retryKeys)->pluck('origin_key')->all());

        $read = [];
        $owing = [];
        foreach ($cases as $case) {
            $caseLines = [];
            $owed = [];
            $allVoid = true;
            $paying = [];
            foreach ($lineKeysOf[$case->id] ?? [] as $lineKey) {
                $line = $lines[$lineKey] ?? null;
                if (! $line instanceof InvoiceLine) {
                    continue;
                }
                $caseLines[] = $line;
                $figure = $figures[$line->id] ?? null;
                $owed[$line->id] = $figure === null ? 0 : $figure->owed();
                $allVoid = $allVoid && $figure !== null && $figure->void;
                foreach ($chargeKeysOfLine[$line->id] ?? [] as $chargeKey) {
                    $charge = $charges[$chargeKey] ?? null;
                    if ($charge instanceof Charge && ($case->failed_charge_id !== null ? $charge->id >= $case->failed_charge_id : $charge->ordered_at >= $case->opened_at)) {
                        $paying[$charge->id] = $charge;
                    }
                }
            }
            ksort($paying);
            $closure = $closures[$case->id] ?? null;
            $void = $caseLines !== [] && $allVoid;
            if (! $closure instanceof RecoveryClosure && ! $void && array_sum($owed) > 0) {
                foreach ($caseLines as $line) {
                    $owing[$line->id] = $line;
                }
            }
            $read[$case->id] = [$caseLines, $owed, $void, array_values($paying), $closure instanceof RecoveryClosure ? $closure : null];
        }
        // Whether a line has ended is asked only where the case's standing turns on it: a case that still owes.
        $endedLines = $this->endedTerms->endedAmong(array_values($owing));

        $facts = [];
        foreach ($cases as $case) {
            [$caseLines, $owed, $void, $paying, $closure] = $read[$case->id];
            $lineEnded = false;
            foreach ($caseLines as $line) {
                $lineEnded = $lineEnded || ($endedLines[$line->id] ?? false);
            }
            $hold = $holds[$case->id] ?? null;
            $facts[$case->id] = new RecoveryCaseFacts(
                $case,
                $caseLines,
                $owed,
                $void,
                $paying,
                $hold instanceof RecoveryHold ? $hold : null,
                $closure,
                array_values(array_intersect($retryKeysOf[$case->id], $tried)),
                $lineEnded,
            );
        }

        return $facts;
    }

    /**
     * Where a case stands now.
     *
     * @param  RecoveryCase  $case  The case.
     */
    public function standing(RecoveryCase $case): RecoveryCaseStanding
    {
        return $this->standingFrom($this->factsOf([$case])[$case->id]);
    }

    /**
     * Where each of some cases stands now, read for them all at once.
     *
     * @param  list<RecoveryCase>  $cases  The cases.
     * @return array<int, RecoveryCaseStanding> By each case's row key.
     */
    public function standingsOf(array $cases): array
    {
        return array_map($this->standingFrom(...), $this->factsOf($cases));
    }

    /**
     * Whether a case is followed up now: open, and held by no admin. Its steps are sent and it is retried
     * only while it is.
     *
     * @param  RecoveryCase  $case  The case.
     */
    public function isFollowedUp(RecoveryCase $case): bool
    {
        $facts = $this->factsOf([$case])[$case->id];

        return $this->standingFrom($facts)->isOpen() && $this->inForce($facts->unreleasedHold) === null;
    }

    /**
     * Whether a case is neither recovered nor closed by an admin: what it is for may have ended, and what
     * it owes may still bring it back (PAY-29).
     *
     * @param  RecoveryCase  $case  The case.
     */
    public function stillOwed(RecoveryCase $case): bool
    {
        return $this->closureOf($case) === null && array_sum($this->owedOf($this->linesOf($case))) > 0;
    }

    /**
     * Whether what a case is for has ended, so the case ends and nothing more is charged for it (PAY-22,
     * PAY-29): a membership whose own standing is lapsed or ended, after which a come-back follows; or a
     * line of it whose term has ended, as the one decider says ({@see EndedTerms::hasEnded()}), a service
     * whose holding expired among them.
     *
     * @param  RecoveryCase  $case  The case.
     */
    public function thingEnded(RecoveryCase $case): bool
    {
        return $this->thingEndedWith($case, $this->endedTerms->firstEnded($this->linesOf($case)) !== null);
    }

    /**
     * Whether what a case is for has ended, whether a line of it has ended asked already ({@see thingEnded()}).
     *
     * @param  RecoveryCase  $case  The case.
     * @param  bool  $lineEnded  Whether the term of a line of it has ended, as the one decider says.
     */
    private function thingEndedWith(RecoveryCase $case, bool $lineEnded): bool
    {
        if ($lineEnded) {
            return true;
        }
        if ($case->type !== InvoiceLineType::MembershipTerm) {
            return false;
        }
        $membership = $this->memberships->find($case->for_record);
        if ($membership === null) {
            return false;
        }
        $standing = $this->standings->ownStandingsAt([$membership], $this->days->now())[$membership->id] ?? null;

        return $standing === Standing::Lapsed || $standing === Standing::Ended;
    }

    /**
     * Whether a case waits for its member to come back (PAY-29, D269): its membership ended with the case
     * not closed by an admin, and its holder is not a member now by any other membership. What the case
     * owed may have been voided since, which it does not ask: the member comes back by a new term, never
     * by paying the old one.
     *
     * @param  RecoveryCase  $case  The case.
     */
    public function awaitsComeBack(RecoveryCase $case): bool
    {
        if ($this->closureOf($case) !== null || ! $this->thingEnded($case)) {
            return false;
        }
        $membership = $this->memberships->find($case->for_record);
        $holder = $membership === null ? null : Person::query()->whereKey($membership->person_id)->first();

        return $holder !== null && $this->standings->personNow($holder)->standing?->isMember() !== true;
    }

    /**
     * The case as it stands now, with its lines, charges, hold, closing and next retry.
     *
     * @param  RecoveryCase  $case  The case.
     */
    public function view(RecoveryCase $case): RecoveryCaseView
    {
        return $this->viewsOf([$case])[0];
    }

    /**
     * Each of some cases as it stands now, read for them all at once in a fixed number of statements but
     * for whether what an open case is for has ended: its payer, where it stands, its lines with their
     * invoices and what each still owes, the charges that pay them, its hold in force, its closing, the day
     * its next retry is due, what its first line says and the day that line was due.
     *
     * @param  list<RecoveryCase>  $cases  The cases.
     * @return list<RecoveryCaseView> In the order given.
     */
    public function viewsOf(array $cases): array
    {
        if ($cases === []) {
            return [];
        }
        $facts = $this->factsOf($cases);
        $payers = $this->payersOf($cases);
        $invoiceKeys = [];
        foreach ($facts as $one) {
            foreach ($one->lines as $line) {
                $invoiceKeys[] = $line->invoice_id;
            }
        }
        $invoices = $invoiceKeys === [] ? [] : Invoice::query()->whereIn('id', array_values(array_unique($invoiceKeys)))->get(['id', 'public_id', 'due_on'])->keyBy('id')->all();
        $currency = $this->ledger->currency();

        $views = [];
        foreach ($cases as $case) {
            $one = $facts[$case->id];
            $standing = $this->standingFrom($one);
            $hold = $this->inForce($one->unreleasedHold);
            $lineViews = [];
            foreach ($one->lines as $line) {
                $invoice = $invoices[$line->invoice_id] ?? null;
                $lineViews[] = new RecoveryCaseLineView($line, $invoice instanceof Invoice ? $invoice->public_id : '', $one->owed[$line->id] ?? 0);
            }
            $first = $one->lines[0] ?? null;
            $firstInvoice = $first === null ? null : ($invoices[$first->invoice_id] ?? null);
            $views[] = new RecoveryCaseView(
                $case,
                $payers[$case->id],
                $standing,
                $lineViews,
                $one->charges,
                $hold,
                $one->closure,
                $standing->isOpen() && $hold === null ? $this->nextRetryFrom($one) : null,
                $currency,
                $first === null ? '' : $first->words,
                $firstInvoice instanceof Invoice ? $firstInvoice->due_on : $case->opened_on,
            );
        }

        return $views;
    }

    /**
     * The cases a person pays for now, a household's among them, the newest first.
     *
     * @param  Person  $payer  The payer.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<RecoveryCase>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function casesOf(Person $payer, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = RecoveryCase::query()->whereRaw(PresentPayer::ofCase().' = ?', [$payer->id])->orderByDesc('id');

        /** @var Page<RecoveryCase>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * The cases a payer pays for now that are open, the oldest first.
     *
     * @param  int  $payerKey  The payer's row key.
     * @return list<RecoveryCase>
     */
    public function openCasesOf(int $payerKey): array
    {
        $cases = array_values(RecoveryCase::query()->whereRaw(PresentPayer::ofCase().' = ?', [$payerKey])->whereNotIn('id', RecoveryClosure::query()->select('recovery_case_id'))->orderBy('id')->get()->all());
        $standings = $this->standingsOf($cases);

        return array_values(array_filter($cases, static fn (RecoveryCase $case): bool => $standings[$case->id]->isOpen()));
    }

    /**
     * The open case of one thing; null where none is open. A thing has at most one open case, since a
     * case is opened only where none is.
     *
     * @param  InvoiceLineType  $type  The type of its lines.
     * @param  string  $forId  The public id of the thing.
     */
    public function openCaseFor(InvoiceLineType $type, string $forId): ?RecoveryCase
    {
        $cases = array_values(RecoveryCase::query()->where('type', $type->value)->where('for_record', $forId)
            ->whereNotIn('id', RecoveryClosure::query()->select('recovery_case_id'))->orderByDesc('id')->get()->all());
        $standings = $this->standingsOf($cases);
        foreach ($cases as $case) {
            if ($standings[$case->id]->isOpen()) {
                return $case;
            }
        }

        return null;
    }

    /**
     * The cases not yet known to be over, in batches by row key: those with no closing whose closing
     * moment has not been announced, for the jobs that retry and announce.
     *
     * @param  int  $afterKey  The row key the batch before ended at; 0 for the first.
     * @param  int  $most  The most to answer.
     * @param  QueryBuilder  $overIds  A query of the public ids of the cases announced as over, left out.
     * @return list<RecoveryCase>
     */
    public function casesAfter(int $afterKey, int $most, QueryBuilder $overIds): array
    {
        return array_values(RecoveryCase::query()->where('id', '>', $afterKey)->whereNotIn('public_id', $overIds)
            ->orderBy('id')->limit($most)->get()->all());
    }

    /**
     * Whether a record is under a case, for a link's token issued for the case (SEC-32, API-24): an invoice
     * that holds one of its lines, and a charge of it.
     *
     * @param  object  $record  The record asked about.
     * @param  RecoveryCase  $case  The case the token was issued for.
     */
    public function isUnder(object $record, RecoveryCase $case): bool
    {
        if ($record instanceof Invoice) {
            return InvoiceLine::query()->where('invoice_id', $record->id)
                ->whereIn('id', RecoveryCaseLine::query()->where('recovery_case_id', $case->id)->select('invoice_line_id'))->exists();
        }
        if ($record instanceof Charge) {
            foreach ($this->chargesOf($case) as $charge) {
                if ($charge->id === $record->id) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The reason the case's latest charge that failed failed; null where none of its charges failed.
     *
     * @param  list<Charge>  $charges  The case's charges, the oldest first.
     */
    public function latestFailure(array $charges): ?PaymentFailureReason
    {
        foreach (array_reverse($charges) as $charge) {
            if ($charge->state === PaymentsChargeState::Failed) {
                return $charge->failure_reason;
            }
        }

        return null;
    }

    /**
     * Whether one of the charges has no outcome yet.
     *
     * @param  list<Charge>  $charges  The charges.
     */
    public function hasChargeUnderWay(array $charges): bool
    {
        foreach ($charges as $charge) {
            if (in_array($charge->state, self::UNDER_WAY, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the schedule retries the case: its latest failure, or the cause it opened with where none of
     * its charges failed since, may work later.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  list<Charge>  $charges  Its charges.
     */
    public function retriedBySchedule(RecoveryCase $case, array $charges): bool
    {
        $latest = $this->latestFailure($charges);
        $cause = $latest === null ? $case->cause : RecoveryCause::ofFailure($latest);

        return $cause === RecoveryCause::TryAgainLater || $cause === RecoveryCause::CompanyFault;
    }

    /**
     * The retry day the schedule owes now: the latest of the retry days that has come and was not tried;
     * null where none is owed, an earlier day missed being passed over.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  list<Charge>  $charges  Its charges.
     */
    public function retryDayDue(RecoveryCase $case, array $charges): ?int
    {
        return $this->dueRetryDay($case, $this->triedKeysOf($case, $charges));
    }

    /**
     * The retry day the schedule owes now, from the retries ordered ({@see retryDayDue()}).
     *
     * @param  RecoveryCase  $case  The case.
     * @param  list<string>  $triedKeys  The origin keys of its retries that were ordered.
     */
    private function dueRetryDay(RecoveryCase $case, array $triedKeys): ?int
    {
        $today = $this->days->today();
        $due = null;
        foreach ($this->retryDays() as $day) {
            if ($this->dayAfter($case, $day) <= $today) {
                $due = $day;
            }
        }
        if ($due === null || in_array(RecoveryRetryKeys::onDay($case->public_id, $due), $triedKeys, true)) {
            return null;
        }

        return $due;
    }

    /**
     * The day a person should get in touch about a case, `Y-m-d` (PAY-26).
     *
     * @param  RecoveryCase  $case  The case.
     */
    public function needsContactOn(RecoveryCase $case): string
    {
        return $this->dayAfter($case, $this->settings->integer(RecoverySettings::NEEDS_CONTACT_DAY));
    }

    /**
     * Where a case stands, from what was read of it.
     *
     * @param  RecoveryCaseFacts  $facts  What was read of it.
     */
    public function standingFrom(RecoveryCaseFacts $facts): RecoveryCaseStanding
    {
        $case = $facts->case;
        if ($facts->closure !== null || $facts->allVoid) {
            return RecoveryCaseStanding::Ended;
        }
        if ($facts->owedTogether() <= 0) {
            return RecoveryCaseStanding::Recovered;
        }
        if ($this->thingEndedWith($case, $facts->lineEnded)) {
            return RecoveryCaseStanding::Ended;
        }
        if ($this->inForce($facts->unreleasedHold) !== null || $this->days->today() >= $this->needsContactOn($case)) {
            return RecoveryCaseStanding::WithAdmins;
        }
        if ($this->hasChargeUnderWay($facts->charges) || ($this->retriedBySchedule($case, $facts->charges) && $this->nextRetryFrom($facts) !== null)) {
            return RecoveryCaseStanding::Retrying;
        }

        return RecoveryCaseStanding::WaitingOnMember;
    }

    /**
     * The day the next retry the schedule makes is due; null where none is to come: today where one is
     * owed now, or the first retry day still ahead.
     *
     * @param  RecoveryCaseFacts  $facts  What was read of the case.
     */
    private function nextRetryFrom(RecoveryCaseFacts $facts): ?string
    {
        $case = $facts->case;
        if (! $this->retriedBySchedule($case, $facts->charges)) {
            return null;
        }
        $today = $this->days->today();
        if ($this->dueRetryDay($case, $facts->triedKeys) !== null) {
            return $today;
        }
        foreach ($this->retryDays() as $day) {
            $on = $this->dayAfter($case, $day);
            if ($on > $today && ! in_array(RecoveryRetryKeys::onDay($case->public_id, $day), $facts->triedKeys, true)) {
                return $on;
            }
        }

        return null;
    }

    /**
     * The origin keys of the schedule's retries of a case that were ordered: among its charges, or any
     * charge with such a key.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  list<Charge>  $charges  Its charges.
     * @return list<string>
     */
    private function triedKeysOf(RecoveryCase $case, array $charges): array
    {
        $keys = array_map(fn (int $day): string => RecoveryRetryKeys::onDay($case->public_id, $day), $this->retryDays());
        $tried = [];
        foreach ($charges as $charge) {
            if ($charge->origin_key !== null && in_array($charge->origin_key, $keys, true)) {
                $tried[] = $charge->origin_key;
            }
        }

        return array_values(array_unique([...$tried, ...array_map(strval(...), Charge::query()->whereIn('origin_key', $keys)->pluck('origin_key')->all())]));
    }

    /**
     * The days after a case opens on which it is retried, as the setting holds them.
     *
     * @return list<int>
     */
    private function retryDays(): array
    {
        return RecoverySettings::retryDays($this->settings->structured(RecoverySettings::RETRY_DAYS));
    }

    /**
     * A day some days after a case opened, `Y-m-d`.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  int  $days  How many days after.
     */
    private function dayAfter(RecoveryCase $case, int $days): string
    {
        return MembershipFacts::addDays($case->opened_on, $days);
    }
}
