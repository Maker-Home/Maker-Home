<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Integrations\PaymentDisputeState;
use App\Http\Resources\Memberships\Money as MoneyResource;
use App\Http\Resources\PaymentReports\PaymentReportsDisputeEvent;
use App\Http\Resources\PaymentReports\PaymentReportsDisputeNote;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\Dispute;
use App\Models\PaymentReports\DisputeEvent;
use App\Models\PaymentReports\DisputeNote;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\PaymentReports\DisputeView;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;

/**
 * The disputes payment companies report (PAY-11, INT-16): each recorded once, the first
 * time any report of it arrives, announced as `payment.disputed`, and in the treasurer's list while it is
 * opened and not decided. Every report of where it stands is kept, once, and the newest by the payment
 * company's own time is where it stands, so a late report never undoes a newer one. A dispute lost is money
 * the payment company took back, so it is on the ledger as a refund of the payment that names it, written
 * the first time a report leaves it lost and never again ({@see Ledger::refundAsMade()}). Nothing else is
 * done to the member: no standing and no membership changes. Admins note what they did, and so does an
 * integration key given the permission, which its note names (API-22).
 */
final readonly class Disputes
{
    /** The state of a dispute's newest report, as SQL over the row `disputes`. */
    public const string STATUS_SQL = '(select e.state from dispute_events e where e.dispute_id = disputes.id order by e.happened_at desc, e.id desc limit 1)';

    /**
     * @param  HookAnnouncer  $hooks  Announces a dispute opened.
     * @param  CursorPager  $pager  Pages the list.
     * @param  Ledger  $ledger  Records a dispute lost as a refund.
     * @param  LoggerInterface  $log  The log.
     * @param  MembershipDays  $days  The organization's days, which a dispute lost counts on.
     * @param  KeyColumns  $keyColumns  Writes who noted a dispute.
     * @param  IntegrationKeyService  $integrationKeys  The integration key that noted one, as the answer gives it.
     * @param  LedgerReader  $ledgerReader  The payment a disputed charge made.
     */
    public function __construct(
        private HookAnnouncer $hooks,
        private CursorPager $pager,
        private Ledger $ledger,
        private LoggerInterface $log,
        private MembershipDays $days,
        private KeyColumns $keyColumns,
        private IntegrationKeyService $integrationKeys,
        private LedgerReader $ledgerReader,
    ) {}

    /**
     * A dispute by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?Dispute
    {
        return Dispute::query()->where('public_id', $publicId)->first();
    }

    /**
     * Record one report of a dispute of a charge: the dispute the first time, announced, and the report
     * where it is not kept already; and, where it now stands lost, the refund it is on the ledger, once.
     * Called in the incoming call's transaction.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose company reported it, with a record.
     * @param  Charge  $charge  The charge it disputes.
     * @param  string  $providerReference  The company's own id for the dispute.
     * @param  PaymentDisputeState  $state  Where the report says it stands.
     * @param  \DateTimeImmutable  $at  When it came to stand so, by the company.
     * @param  ?Money  $amount  The amount it names.
     */
    public function record(InstalledPlugin $plugin, Charge $charge, string $providerReference, PaymentDisputeState $state, \DateTimeImmutable $at, ?Money $amount): Dispute
    {
        $dispute = Dispute::query()->where('plugin_id', $plugin->recordId)->where('provider_reference', $providerReference)->lockForUpdate()->first();
        if ($dispute === null) {
            $dispute = new Dispute(['plugin_id' => $plugin->recordId, 'provider_reference' => $providerReference, 'charge_id' => $charge->id, 'person_id' => $charge->person_id]);
            $dispute->save();
            $payer = Person::query()->whereKey($charge->person_id)->value('public_id');
            $this->hooks->announce(HookName::PaymentDisputed, [
                'disputeId' => $dispute->public_id,
                'chargeId' => $charge->public_id,
                'paymentId' => $this->paymentOf($dispute)?->public_id,
                'personId' => is_string($payer) ? $payer : null,
            ]);
            $this->log->info('A payment was disputed', ['disputeId' => $dispute->public_id, 'chargeId' => $charge->public_id]);
        }
        $moment = $at->format('Y-m-d H:i:s.uP');
        $kept = DisputeEvent::query()->where('dispute_id', $dispute->id)->where('state', $state->value)->where('happened_at', $moment)->exists();
        if (! $kept) {
            (new DisputeEvent(['dispute_id' => $dispute->id, 'state' => $state, 'happened_at' => $at, 'amount' => $amount?->amount, 'currency' => $amount?->currency]))->save();
            $this->log->info('A dispute\'s report was recorded', ['disputeId' => $dispute->public_id, 'state' => $state->value]);
        }
        if ($this->statusOf($dispute) === PaymentDisputeState::Lost) {
            $this->recordLost($dispute, $amount);
        }

        return $dispute;
    }

    /**
     * Put a dispute lost on the ledger as a refund of its payment that names it, under the reference
     * `dispute:` and its id, so a second report writes none. It is of the amount the dispute names, where
     * that is in the payment's currency, and of the whole payment otherwise. It counts on the day the
     * company says the dispute was lost, its newest report, in the organization's time zone (PAY-69).
     *
     * @param  Dispute  $dispute  The dispute, lost.
     * @param  ?Money  $amount  The amount its report names.
     */
    private function recordLost(Dispute $dispute, ?Money $amount): void
    {
        $payment = $this->paymentOf($dispute);
        if ($payment === null) {
            $this->log->warning('A dispute was lost of a charge whose payment is not on the ledger yet', ['disputeId' => $dispute->public_id]);

            return;
        }
        $taken = $amount !== null && $amount->amount > 0 && $amount->currency === $payment->currency ? $amount->amount : $payment->amount;
        $sessions = $this->eventsOf($dispute);
        $lostOn = $this->days->dayOf($sessions[count($sessions) - 1]->happened_at);
        $recorded = $this->ledger->refundAsMade($payment, 'dispute:'.$dispute->public_id, 'Taken back by the payment company: a dispute lost.', $taken, disputeKey: $dispute->id, by: ActedBy::system(), givenBackOn: $lostOn);
        if ($recorded instanceof Refusal) {
            $this->log->error('A dispute lost could not be recorded on the ledger, and waits for an admin', ['disputeId' => $dispute->public_id, 'code' => $recorded->code->value]);
        }
    }

    /**
     * A dispute as it is read: with its payer, its charge and payment, where it stands and its reports.
     *
     * @param  Dispute  $dispute  The dispute.
     */
    public function view(Dispute $dispute): DisputeView
    {
        return $this->views([$dispute])[0];
    }

    /**
     * Some disputes as each is read, as {@see view()} reads one: each fact of them all read once for them
     * all, so a page of disputes costs what one does.
     *
     * @param  list<Dispute>  $disputes  The disputes.
     * @return list<DisputeView> In the order given.
     */
    public function views(array $disputes): array
    {
        if ($disputes === []) {
            return [];
        }
        $keys = array_values(array_unique(array_map(static fn (Dispute $dispute): int => $dispute->id, $disputes)));
        $events = [];
        foreach (DisputeEvent::query()->whereIn('dispute_id', $keys)->orderBy('happened_at')->orderBy('id')->get() as $event) {
            $events[$event->dispute_id][] = new PaymentReportsDisputeEvent($event->state, $event->happened_at, $event->amount === null ? null : new MoneyResource($event->amount, (string) $event->currency));
        }
        $payers = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Dispute $dispute): int => $dispute->personKey(), $disputes))))->get()->keyBy('id');
        $charges = Charge::query()->whereKey(array_values(array_unique(array_map(static fn (Dispute $dispute): int => $dispute->charge_id, $disputes))))->get()->keyBy('id');
        $payments = $this->ledgerReader->paymentsByReference(array_values(array_map(static fn (Charge $charge): string => $charge->public_id, $charges->all())));
        $statuses = $this->statusesOf($disputes);

        return array_map(static function (Dispute $dispute) use ($events, $payers, $charges, $payments, $statuses): DisputeView {
            $payer = $payers->get($dispute->personKey()) ?? throw new \LogicException('A dispute names a payer on file.');
            $charge = $charges->get($dispute->charge_id) ?? throw new \LogicException('A dispute names a charge on file.');

            return new DisputeView($dispute, $payer, $charge->publicId(), ($payments[$charge->public_id] ?? null)?->publicId(), $statuses[$dispute->id], $events[$dispute->id] ?? []);
        }, $disputes);
    }

    /**
     * One page of a dispute's notes, the oldest first, each naming the admin or the integration key that wrote it, and
     * the payer it is about.
     *
     * @return Page<PaymentReportsDisputeNote>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function notesPage(Dispute $dispute, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = DisputeNote::query()->where('dispute_id', $dispute->id)->orderBy('id');
        $found = $this->pager->page($query, $page);
        if ($found instanceof Refusal) {
            return $found;
        }
        /** @var list<DisputeNote> $written */
        $written = array_values(array_filter($found->items, static fn (mixed $note): bool => $note instanceof DisputeNote));
        $integrationKeys = $this->integrationKeys->referencesOf(array_map(static fn (DisputeNote $note): ?int => $note->written_by_integration_key_id, $written));
        $writerKeys = array_values(array_unique(array_filter(array_map(static fn (DisputeNote $note): ?int => $note->written_by_person_id, $written))));
        $people = Person::query()->whereKey([...$writerKeys, $dispute->personKey()])->get()->keyBy('id')->all();
        $payer = ($people[$dispute->personKey()] ?? throw new \LogicException('A dispute names a payer on file.'))->publicId();

        return $found->withItems(array_map(static function (DisputeNote $note) use ($people, $payer, $integrationKeys): PaymentReportsDisputeNote {
            $by = $note->written_by_person_id === null ? null : ($people[$note->written_by_person_id] ?? null)?->publicId();
            $key = $note->written_by_integration_key_id === null ? null : ($integrationKeys[$note->written_by_integration_key_id] ?? null);

            return new PaymentReportsDisputeNote($payer, $note->publicId(), $note->words, $note->created_at, $by, $key);
        }, $written));
    }

    /**
     * The public id of a dispute's payer.
     *
     * @throws \LogicException When the payer is not on file, which a merge, the only way a person goes, never leaves.
     */
    public function payerIdOf(Dispute $dispute): PublicId
    {
        return (Person::query()->whereKey($dispute->personKey())->first() ?? throw new \LogicException('A dispute names a payer on file.'))->publicId();
    }

    /**
     * Note a dispute (PAY-11).
     *
     * @param  Dispute  $dispute  The dispute.
     * @param  string  $words  The note.
     * @param  ActedBy  $by  The admin who writes it, or the integration key.
     */
    public function note(Dispute $dispute, string $words, ActedBy $by): DisputeNote
    {
        $note = new DisputeNote(['dispute_id' => $dispute->id, ...$this->keyColumns->columns($by, 'dispute_notes', 'written'), 'words' => $words]);
        $note->save();

        return $note;
    }

    /**
     * Every report of a dispute, the oldest first by the company's own time.
     *
     * @param  Dispute  $dispute  The dispute.
     * @return list<DisputeEvent>
     */
    public function eventsOf(Dispute $dispute): array
    {
        return array_values(DisputeEvent::query()->where('dispute_id', $dispute->id)->orderBy('happened_at')->orderBy('id')->get()->all());
    }

    /**
     * Every note of a dispute, the oldest first.
     *
     * @param  Dispute  $dispute  The dispute.
     * @return list<DisputeNote>
     */
    public function notesOf(Dispute $dispute): array
    {
        return array_values(DisputeNote::query()->where('dispute_id', $dispute->id)->orderBy('id')->get()->all());
    }

    /**
     * Where a dispute stands: its newest report by the company's own time.
     *
     * @param  Dispute  $dispute  The dispute.
     */
    public function statusOf(Dispute $dispute): PaymentDisputeState
    {
        return $this->statusesOf([$dispute])[$dispute->id];
    }

    /**
     * Where each of some disputes stands, as {@see statusOf()} says it for one: its newest report by the
     * company's own time, read for them all in one statement.
     *
     * @param  list<Dispute>  $disputes  The disputes.
     * @return array<int, PaymentDisputeState> By the dispute's row key, for each asked.
     */
    public function statusesOf(array $disputes): array
    {
        if ($disputes === []) {
            return [];
        }
        $statuses = array_fill_keys(array_map(static fn (Dispute $dispute): int => $dispute->id, $disputes), PaymentDisputeState::Opened);
        // The oldest first, so the newest of each is the last written.
        foreach (DisputeEvent::query()->whereIn('dispute_id', array_keys($statuses))->orderBy('happened_at')->orderBy('id')->get() as $session) {
            $statuses[$session->dispute_id] = $session->state;
        }

        return $statuses;
    }

    /**
     * The charge a dispute is about.
     *
     * @param  Dispute  $dispute  The dispute.
     */
    public function chargeOf(Dispute $dispute): Charge
    {
        return Charge::query()->whereKey($dispute->charge_id)->firstOrFail();
    }

    /**
     * The payment its charge made on the ledger; null where none was recorded.
     *
     * @param  Dispute  $dispute  The dispute.
     */
    public function paymentOf(Dispute $dispute): ?Payment
    {
        $charge = Charge::query()->whereKey($dispute->charge_id)->value('public_id');

        return is_string($charge) ? $this->ledgerReader->paymentByReference($charge) : null;
    }

    /**
     * The payer of a dispute: its charge's.
     *
     * @param  Dispute  $dispute  The dispute.
     */
    public function payerOf(Dispute $dispute): Person
    {
        return Person::query()->whereKey($dispute->personKey())->firstOrFail();
    }

    /**
     * One page of the disputes, the newest first, every one or only those opened and not decided.
     *
     * @param  bool  $openOnly  Whether to list only those opened and not decided.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Dispute>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(bool $openOnly, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($openOnly);

        /** @var Page<Dispute>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Where a dispute stands in the list of disputes (ADM-1, PAY-11): the disputes on either
     * side, its place and the total, placed by its own row whether or not the filter keeps it now.
     *
     * @param  bool  $openOnly  Whether the list holds only those opened and not decided.
     * @param  Dispute  $dispute  The dispute.
     * @return Neighbors<Dispute>
     */
    public function neighbors(bool $openOnly, Dispute $dispute): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($openOnly);

        /** @var Neighbors<Dispute> */
        return $this->pager->neighbors($query, $dispute);
    }

    /**
     * The list of disputes, as a page of it and a dispute's neighbors both read it: every one or only those
     * opened and not decided, the newest first by row key, which holds no null and makes the order total.
     *
     * @param  bool  $openOnly  Whether to keep only those opened and not decided.
     * @return Builder<Dispute>
     */
    private function listQuery(bool $openOnly): Builder
    {
        return ($openOnly ? $this->open() : Dispute::query())->orderByDesc('id');
    }

    /**
     * The disputes opened and not decided: those whose newest report says opened.
     *
     * @return Builder<Dispute>
     */
    public function open(): Builder
    {
        return Dispute::query()->whereRaw(self::STATUS_SQL.' = ?', [PaymentDisputeState::Opened->value]);
    }
}
