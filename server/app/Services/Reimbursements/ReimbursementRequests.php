<?php

declare(strict_types=1);

namespace App\Services\Reimbursements;

use App\Contracts\Capabilities\SettingChoice;
use App\Contracts\HookAnnouncer;
use App\Contracts\Sessions\Teaching;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Files\FileRefusalReason;
use App\Enums\Reimbursements\ReimbursementMethod;
use App\Enums\Reimbursements\ReimbursementRequestEnd;
use App\Models\InstructorPay\PersonEarning;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditVoid;
use App\Models\People\Person;
use App\Models\Reimbursements\ReimbursementRequest;
use App\Models\Sessions\Session;
use App\Services\InstructorPay\PersonEarnings;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\Ledger;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FileRefused;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Reimbursements\ReimbursementRefused;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Reimbursement requests (docs/design.md PAY-74 to PAY-77): the one place a request is made, answered and ended.
 *
 * A person asks to be paid back for something they bought for the organization, with the amount, what it was
 * for, the way they ask for it, paid out or credit, and one to three pictures of the receipt, kept in the same
 * transaction, so a request never stands without its receipt ({@see self::create()}). A request may name a class
 * the person is named on as an instructor, canceled or submitted or not. The request waits until one of three
 * ends it, under its row's lock: the treasurer approves it, for the amount asked or another not below nothing
 * with a reason, the way prefilled with the person's, which writes in the same transaction either one
 * `reimbursement` line owed to the person ({@see PersonEarnings::reimburse()}) or a credit on the ledger
 * that names the request ({@see Ledger::giveCredit()}); the treasurer declines it with a reason; or the person
 * withdraws it. An approved request is voided with a reason: a line not paid by the negating line
 * ({@see PersonEarnings::voidReimbursement()}), a credit none of which is spent by the void that takes it
 * back whole ({@see Ledger::voidCredit()}); the request is then voided, worked out from those. A request of the
 * treasurer's own is answered as anyone's. Each act is announced, and the person is told of an approval, a
 * decline and a void by those hooks.
 */
final readonly class ReimbursementRequests
{
    /** What the source record of a credit given for a request starts with, before the request's id. */
    public const string CREDIT_SOURCE_PREFIX = 'reimbursementRequest:';

    /** The most characters a credit's reason keeps. */
    private const int CREDIT_REASON_MOST = 500;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  ReimbursementReceipts  $receipts  Keeps the receipts.
     * @param  PersonEarnings  $earnings  Writes the line of a paid-out approval and of its void.
     * @param  Ledger  $ledger  Gives the credit of an approval as credit, and takes it back on a void.
     * @param  Teaching  $teaching  Whether a class names the person as an instructor.
     * @param  HookAnnouncer  $hooks  Announces each act.
     * @param  KeyColumns  $keyColumns  Writes who ended a request.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ReimbursementReceipts $receipts,
        private PersonEarnings $earnings,
        private Ledger $ledger,
        private Teaching $teaching,
        private HookAnnouncer $hooks,
        private KeyColumns $keyColumns,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Ask for a reimbursement, with its receipts, all in one transaction.
     *
     * @param  Person  $person  The person who asks, for themselves.
     * @param  ?string  $sessionId  The public id of the class it is asked on, which names the person as an instructor; null for none.
     * @param  Money  $amount  What is asked, above nothing, in the organization's currency.
     * @param  string  $description  What it was for.
     * @param  ReimbursementMethod  $method  The way the person asks to be paid back.
     * @param  list<\SplFileObject>  $receipts  One to three pictures of the receipt.
     * @return ReimbursementRequest|Refusal A refusal with code `unknownReference` naming `sessionId` for a class that
     *                                      is not there or does not name the person as an instructor; `fileRefused` naming the
     *                                      receipt at fault, for a file of another type, too large, too wide or
     *                                      tall, or empty; or `unavailable` when no storage plugin can take a file
     *                                      now; nothing is kept.
     */
    public function create(Person $person, ?string $sessionId, Money $amount, string $description, ReimbursementMethod $method, array $receipts): ReimbursementRequest|Refusal
    {
        $session = $sessionId === null ? null : Session::query()->where('public_id', $sessionId)->first();
        if ($sessionId !== null && ($session === null || ! $this->teaching->isNamedInstructor($person->id, $session->id))) {
            return new Refusal(RefusalCode::UnknownReference, 'You can name only a class you teach.', 'The class named does not name the person as an instructor.', ['sessionId' => 'Name a class you teach, or none.']);
        }
        $sizes = [];
        foreach ($receipts as $index => $receipt) {
            $measured = $this->receipts->measure($receipt);
            if ($measured instanceof FileRefused) {
                return self::fileRefusal($index, $measured);
            }
            // A receipt not measured is empty or too large, which the stored files refuse below.
            $sizes[$index] = $measured ?? [1, 1];
        }
        try {
            return $this->connections->connection()->transaction(function () use ($person, $session, $amount, $description, $method, $receipts, $sizes): ReimbursementRequest {
                $request = new ReimbursementRequest([
                    'person_id' => $person->id,
                    'session_id' => $session?->id,
                    'amount' => $amount->amount,
                    'currency' => $amount->currency,
                    'description' => $description,
                    'method' => $method,
                    'ended_at' => null,
                    'ended_as' => null,
                    ...$this->keyColumns->columns(ActedBy::system(), 'reimbursement_requests', 'ended'),
                    'end_reason' => null,
                    'approved_amount' => null,
                    'earning_id' => null,
                    'credit_id' => null,
                ]);
                $request->save();
                foreach ($receipts as $index => $receipt) {
                    $kept = $this->receipts->keep($request, $index, $sizes[$index], $receipt);
                    if ($kept instanceof FileRefused) {
                        throw new ReimbursementRefused(self::fileRefusal($index, $kept));
                    }
                    if ($kept instanceof Refusal) {
                        throw new ReimbursementRefused($kept);
                    }
                }
                $this->announce(HookName::ReimbursementRequestCreated, $request, $person->public_id, $session?->public_id);
                $this->log->info('A person asked for a reimbursement', ['reimbursementRequestId' => $request->public_id, 'sessionId' => $session?->public_id, 'method' => $method->value]);

                return $request;
            });
        } catch (ReimbursementRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Approve a request that waits, for the amount asked or, with a reason, for any other amount not below
     * nothing, the way it is paid back stated: paid out writes one `reimbursement` line owed to the person, naming
     * the class where the request does; credit writes one credit to the person on the ledger, naming the request.
     * Either is written in the same transaction.
     *
     * @param  ReimbursementRequest  $request  The request.
     * @param  ?Money  $amount  What is approved, in the request's currency; null for the amount asked.
     * @param  ?string  $reason  Why the amount approved differs from what was asked; null where the amount asked is approved.
     * @param  ?ReimbursementMethod  $method  The way it is paid back; null for the way the person asked.
     * @param  ActedBy  $by  Who approves it: a person or a key.
     * @param  ?SettingChoice  $expenseAccount  The receipt's expense account in the books (PAY-76); null for none named.
     * @return ReimbursementRequest|Refusal A refusal: `reimbursementRequestEnded` for a request that no longer
     *                                      waits; `invalidArgument` naming `amount` for an amount below nothing, in
     *                                      another currency, or of nothing as credit, or naming `reason` for an
     *                                      amount that differs from what was asked with no reason; `notFound` for
     *                                      a person merged into another while the credit was on its way.
     */
    public function approve(ReimbursementRequest $request, ?Money $amount, ?string $reason, ?ReimbursementMethod $method, ActedBy $by, ?SettingChoice $expenseAccount = null): ReimbursementRequest|Refusal
    {
        $approved = $amount ?? $request->money();
        $way = $method ?? $request->method;
        if ($approved->currency !== $request->currency) {
            return StandardRefusals::invalidArgument(['amount.currency' => "The request is in {$request->currency}."]);
        }
        if ($approved->amount < 0) {
            return StandardRefusals::invalidArgument(['amount.amount' => 'Approve nothing or more.']);
        }
        if ($way === ReimbursementMethod::Credit && $approved->amount === 0) {
            return StandardRefusals::invalidArgument(['amount.amount' => 'Credit is more than nothing. Approve it paid out, or decline it.']);
        }
        $differs = $approved->amount !== $request->amount;
        if ($differs && ($reason === null || trim($reason) === '')) {
            return StandardRefusals::invalidArgument(['reason' => 'Say why the amount differs from what was asked.']);
        }

        try {
            return $this->connections->connection()->transaction(function () use ($request, $approved, $way, $differs, $reason, $by, $expenseAccount): ReimbursementRequest|Refusal {
                $locked = ReimbursementRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
                if ($locked->ended_as !== null) {
                    return self::ended('approve', $locked->ended_as->value);
                }
                $locked->expense_account_reference = $expenseAccount?->id;
                $locked->expense_account_name = $expenseAccount?->name;
                if ($way === ReimbursementMethod::Credit) {
                    $locked->credit_id = $this->credit($locked, $approved)->id;
                } else {
                    $locked->earning_id = $this->earnings->reimburse($locked, $approved, $by)->id;
                }
                $locked->approved_amount = $approved->amount;
                $this->end($locked, ReimbursementRequestEnd::Approved, $by, $differs ? $reason : null);
                $this->announceEnd(HookName::ReimbursementRequestApproved, $locked, ['method' => $way->value]);

                return $locked;
            });
        } catch (ReimbursementRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Decline a request that waits, with a reason its person is told.
     *
     * @param  ReimbursementRequest  $request  The request.
     * @param  string  $reason  Why, as the person reads it.
     * @param  ActedBy  $by  Who declines it: a person or a key.
     * @return ReimbursementRequest|Refusal A refusal with code `reimbursementRequestEnded` for a request that no longer waits.
     */
    public function decline(ReimbursementRequest $request, string $reason, ActedBy $by): ReimbursementRequest|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($request, $reason, $by): ReimbursementRequest|Refusal {
            $locked = ReimbursementRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($locked->ended_as !== null) {
                return self::ended('decline', $locked->ended_as->value);
            }
            $this->end($locked, ReimbursementRequestEnd::Declined, $by, $reason);
            $this->announceEnd(HookName::ReimbursementRequestDeclined, $locked);

            return $locked;
        });
    }

    /**
     * Withdraw a request, by the person who asked alone: one that waits ends as withdrawn, and one withdrawn
     * already is answered as it stands, so twice is the same as once.
     *
     * @param  ReimbursementRequest  $request  The request.
     * @param  Person  $by  Who withdraws it.
     * @return ReimbursementRequest|Refusal A refusal with code `reimbursementRequestEnded` for one approved or declined.
     *
     * @throws \LogicException For another person's request, which the operation refuses first.
     */
    public function withdraw(ReimbursementRequest $request, Person $by): ReimbursementRequest|Refusal
    {
        if ($by->id !== $request->person_id) {
            throw new \LogicException('Only the person who asked withdraws a reimbursement request: the operation refuses anyone else first.');
        }

        return $this->connections->connection()->transaction(function () use ($request, $by): ReimbursementRequest|Refusal {
            $locked = ReimbursementRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($locked->ended_as === ReimbursementRequestEnd::Withdrawn) {
                return $locked;
            }
            if ($locked->ended_as !== null) {
                return self::ended('withdraw', $locked->ended_as->value);
            }
            $this->end($locked, ReimbursementRequestEnd::Withdrawn, ActedBy::person($by), null);
            $this->announceEnd(HookName::ReimbursementRequestWithdrawn, $locked);

            return $locked;
        });
    }

    /**
     * Void an approved request, with a reason its person is told: a paid-out one whose line is not paid by the
     * negating line, naming the request's line; a credited one none of whose credit is spent by the void that takes
     * the credit back whole. The request reads voided from then on.
     *
     * @param  ReimbursementRequest  $request  The request.
     * @param  string  $reason  Why.
     * @param  ActedBy  $by  Who voids it: a person or a key.
     * @return ReimbursementRequest|Refusal A refusal: `reimbursementRequestEnded` for a request not approved, or
     *                                      voided already; `earningNotPayable` where its line is on a payment
     *                                      that stands, which is voided first; `notEnoughCredit` where any of
     *                                      its credit is spent, paid out or held; `notFound` for a person merged
     *                                      into another while it was on its way.
     */
    public function void(ReimbursementRequest $request, string $reason, ActedBy $by): ReimbursementRequest|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($request, $reason, $by): ReimbursementRequest {
                $locked = ReimbursementRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
                if ($locked->ended_as !== ReimbursementRequestEnd::Approved || ($locked->earning_id === null && $locked->credit_id === null)) {
                    throw new ReimbursementRefused(self::ended('void', $locked->ended_as === null ? 'waiting' : $locked->ended_as->value));
                }
                $voided = $locked->credit_id !== null ? $this->voidCredit($locked->credit_id, $reason, $by) : $this->earnings->voidReimbursement(PersonEarning::query()->whereKey($locked->earning_id)->firstOrFail(), $reason, $by);
                if ($voided instanceof Refusal) {
                    throw new ReimbursementRefused($voided);
                }
                $this->announceEnd(HookName::ReimbursementRequestVoided, $locked);
                $this->log->info('A reimbursement request was voided', ['reimbursementRequestId' => $locked->public_id]);

                return $locked;
            });
        } catch (ReimbursementRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * The refusal of an act on a request that no longer waits, or is not approved for a void.
     *
     * @param  'approve'|'decline'|'withdraw'|'void'  $act  What was asked.
     * @param  string  $state  Where the request stands, in a word: approved, declined, withdrawn, voided or waiting.
     */
    public static function ended(string $act, string $state): Refusal
    {
        $words = $state === 'waiting' ? 'It is not approved yet.' : "It was {$state} already.";

        return new Refusal(RefusalCode::ReimbursementRequestEnded, "You can't {$act} this reimbursement request. {$words}", "The reimbursement request stands as {$state}.");
    }

    /**
     * Give the credit of an approval, to the request's person, naming the request, inside the approval's
     * transaction.
     *
     * @param  ReimbursementRequest  $request  The request, its row locked.
     * @param  Money  $amount  What is approved, above nothing.
     *
     * @throws ReimbursementRefused With the ledger's refusal, which undoes the approval.
     * @throws \LogicException When the request's person is not on file.
     */
    private function credit(ReimbursementRequest $request, Money $amount): Credit
    {
        $person = Person::query()->whereKey($request->person_id)->first() ?? throw new \LogicException('The person of a reimbursement request is never removed.');
        $given = $this->ledger->giveCredit($person, $amount, mb_substr("Reimbursement: {$request->description}", 0, self::CREDIT_REASON_MOST), self::CREDIT_SOURCE_PREFIX.$request->public_id);
        if ($given instanceof Refusal) {
            throw new ReimbursementRefused($given);
        }

        return $given;
    }

    /**
     * Take back the credit of an approval, once: a credit voided already is the request voided already.
     *
     * @param  int  $creditKey  The credit's row key.
     * @param  string  $reason  Why.
     * @param  ActedBy  $by  Who voids it.
     */
    private function voidCredit(int $creditKey, string $reason, ActedBy $by): CreditVoid|Refusal
    {
        if (CreditVoid::query()->where('credit_id', $creditKey)->exists()) {
            return self::ended('void', 'voided');
        }

        return $this->ledger->voidCredit(Credit::query()->whereKey($creditKey)->firstOrFail(), $reason, $by);
    }

    /**
     * End a request once, with how, by whom and why.
     *
     * @param  ReimbursementRequest  $request  The request, locked.
     * @param  ReimbursementRequestEnd  $as  How it ends.
     * @param  ActedBy  $by  Who ended it: a person or a key.
     * @param  ?string  $reason  The treasurer's reason; null for none.
     */
    private function end(ReimbursementRequest $request, ReimbursementRequestEnd $as, ActedBy $by, ?string $reason): void
    {
        $request->ended_at = CarbonImmutable::instance($this->clock->now());
        $request->ended_as = $as;
        $request->fill($this->keyColumns->columns($by, 'reimbursement_requests', 'ended'));
        $request->end_reason = $reason;
        $request->save();
        $this->log->info('A reimbursement request ended', ['reimbursementRequestId' => $request->public_id, 'as' => $as->value]);
    }

    /**
     * Announce an act on a request that was made already.
     *
     * @param  HookName  $hook  The hook.
     * @param  ReimbursementRequest  $request  The request, locked.
     * @param  array<string, string>  $details  Plain facts the hook carries beside the ids.
     */
    private function announceEnd(HookName $hook, ReimbursementRequest $request, array $details = []): void
    {
        $sessionId = $request->session_id === null ? null : Session::query()->whereKey($request->session_id)->value('public_id');
        $this->announce(
            $hook,
            $request,
            (string) Person::query()->whereKey($request->person_id)->value('public_id'),
            is_string($sessionId) ? $sessionId : null,
            $details,
        );
    }

    /**
     * Announce a hook of a request.
     *
     * @param  HookName  $hook  The hook.
     * @param  ReimbursementRequest  $request  The request.
     * @param  string  $personId  The public id of the person who asked.
     * @param  ?string  $sessionId  The session's public id; null for a request that names none.
     * @param  array<string, string>  $details  Plain facts the hook carries beside the ids.
     */
    private function announce(HookName $hook, ReimbursementRequest $request, string $personId, ?string $sessionId, array $details = []): void
    {
        $this->hooks->announce($hook, [
            'reimbursementRequestId' => $request->public_id,
            'personId' => $personId,
            ...($sessionId === null ? [] : ['sessionId' => $sessionId]),
            ...$details,
        ]);
    }

    /**
     * The refusal of a receipt refused for its type or its size.
     *
     * @param  int  $index  Its place among the receipts sent.
     * @param  FileRefused  $refused  Why.
     */
    private static function fileRefusal(int $index, FileRefused $refused): Refusal
    {
        $words = $refused->reason === FileRefusalReason::TooLarge
            ? 'A receipt is at most 5 MB and 8,192 pixels on a side.'
            : 'A receipt is a PNG, JPEG or WebP picture.';

        return new Refusal(RefusalCode::FileRefused, "That receipt can't be taken. {$words}", "The receipt was refused: {$refused->reason->value}.", ["receiptsBase64.{$index}" => $refused->message]);
    }
}
