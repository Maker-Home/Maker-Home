<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Files\FileRefusalReason;
use App\Enums\InstructorPay\ReimbursementRequestEnd;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\ReimbursementRequest;
use App\Models\People\Person;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FileRefused;
use App\Support\InstructorPay\ReimbursementRefused;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Reimbursement requests (docs/design.md INS-9 to INS-11): the one place a request is made, answered and ended.
 *
 * An instructor of a class asks to be paid back for supplies they bought for it, with the amount, what it was
 * for and one to three pictures of the receipt, kept in the same transaction, so a request never stands without
 * its receipt ({@see self::create()}). Who may ask is the permission's, through the relationship instructor; a
 * class canceled or submitted takes one as any. The request waits until one of three ends it, under its row's
 * lock: the treasurer approves it, for the amount asked or less with a reason, which writes one `reimbursement`
 * line of the instructor's pay for the class in the same transaction ({@see InstructorEarnings::reimburse()});
 * the treasurer declines it with a reason; or the instructor withdraws it. An approved request whose line is not
 * paid is voided with a reason, which writes the negating line ({@see InstructorEarnings::voidReimbursement()}):
 * the request is then voided, worked out from that line. A request of the treasurer's own is answered as anyone's.
 * Each act is announced, and the instructor is told of an approval, a decline and a void by those hooks.
 */
final readonly class ReimbursementRequests
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  ReimbursementReceipts  $receipts  Keeps the receipts.
     * @param  InstructorEarnings  $earnings  Writes the line of an approval and of a void.
     * @param  HookAnnouncer  $hooks  Announces each act.
     * @param  KeyColumns  $keyColumns  Writes who ended a request.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ReimbursementReceipts $receipts,
        private InstructorEarnings $earnings,
        private HookAnnouncer $hooks,
        private KeyColumns $keyColumns,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Ask for a reimbursement on a class, with its receipts, all in one transaction.
     *
     * @param  Person  $person  The instructor who asks, for themselves.
     * @param  Event  $event  The class.
     * @param  Money  $amount  What is asked, above nothing, in the organization's currency.
     * @param  string  $description  What it was for.
     * @param  list<\SplFileObject>  $receipts  One to three pictures of the receipt.
     * @return ReimbursementRequest|Refusal A refusal with code `fileRefused` naming the receipt at fault, for a
     *                                      file of another type, too large, too wide or tall, or empty; or
     *                                      `unavailable` when no storage plugin can take a file now; nothing
     *                                      is kept.
     */
    public function create(Person $person, Event $event, Money $amount, string $description, array $receipts): ReimbursementRequest|Refusal
    {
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
            return $this->connections->connection()->transaction(function () use ($person, $event, $amount, $description, $receipts, $sizes): ReimbursementRequest {
                $request = new ReimbursementRequest([
                    'person_id' => $person->id,
                    'event_id' => $event->id,
                    'amount' => $amount->amount,
                    'currency' => $amount->currency,
                    'description' => $description,
                    'ended_at' => null,
                    'ended_as' => null,
                    ...$this->keyColumns->columns(ActedBy::system(), 'reimbursement_requests', 'ended'),
                    'end_reason' => null,
                    'approved_amount' => null,
                    'earning_id' => null,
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
                $this->announce(HookName::ReimbursementRequestCreated, $request, $person->public_id, $event->public_id);
                $this->log->info('An instructor asked for a reimbursement', ['reimbursementRequestId' => $request->public_id, 'eventId' => $event->public_id]);

                return $request;
            });
        } catch (ReimbursementRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Approve a request that waits, for the amount asked or, with a reason, for any other amount not below
     * nothing: one `reimbursement` line of the instructor's pay for the class is written for the amount
     * approved, in the same transaction.
     *
     * @param  ReimbursementRequest  $request  The request.
     * @param  ?Money  $amount  What is approved, in the request's currency; null for the amount asked.
     * @param  ?string  $reason  Why the amount approved differs from what was asked; null where the amount asked is approved.
     * @param  ActedBy  $by  Who approves it: a person or a key.
     * @return ReimbursementRequest|Refusal A refusal: `reimbursementRequestEnded` for a request that no longer
     *                                      waits; `malformed` naming `amount` for an amount below nothing or in
     *                                      another currency, or naming `reason` for an amount that differs from
     *                                      what was asked with no reason.
     */
    public function approve(ReimbursementRequest $request, ?Money $amount, ?string $reason, ActedBy $by): ReimbursementRequest|Refusal
    {
        $approved = $amount ?? $request->money();
        if ($approved->currency !== $request->currency) {
            return StandardRefusals::malformed(['amount.currency' => "The request is in {$request->currency}."]);
        }
        if ($approved->amount < 0) {
            return StandardRefusals::malformed(['amount.amount' => 'Approve nothing or more.']);
        }
        $differs = $approved->amount !== $request->amount;
        if ($differs && ($reason === null || trim($reason) === '')) {
            return StandardRefusals::malformed(['reason' => 'Say why the amount differs from what was asked.']);
        }

        return $this->connections->connection()->transaction(function () use ($request, $approved, $differs, $reason, $by): ReimbursementRequest|Refusal {
            $locked = ReimbursementRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($locked->ended_as !== null) {
                return self::ended('approve', $locked->ended_as->value);
            }
            $line = $this->earnings->reimburse($locked, $approved, $by);
            $locked->approved_amount = $approved->amount;
            $locked->earning_id = $line->id;
            $this->end($locked, ReimbursementRequestEnd::Approved, $by, $differs ? $reason : null);
            $this->announceEnd(HookName::ReimbursementRequestApproved, $locked);

            return $locked;
        });
    }

    /**
     * Decline a request that waits, with a reason the instructor is told.
     *
     * @param  ReimbursementRequest  $request  The request.
     * @param  string  $reason  Why, as the instructor reads it.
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
     * Withdraw a request, by the instructor who asked alone: one that waits ends as withdrawn, and one withdrawn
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
            throw new \LogicException('Only the instructor who asked withdraws a reimbursement request: the operation refuses anyone else first.');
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
     * Void an approved request whose line is not paid, with a reason the instructor is told: the negating line
     * is written, naming the request's line, and the request reads voided from then on.
     *
     * @param  ReimbursementRequest  $request  The request.
     * @param  string  $reason  Why.
     * @param  ActedBy  $by  Who voids it: a person or a key.
     * @return ReimbursementRequest|Refusal A refusal: `reimbursementRequestEnded` for a request not approved, or
     *                                      voided already; `earningNotPayable` where its line is on a payment
     *                                      that stands, which is voided first.
     */
    public function void(ReimbursementRequest $request, string $reason, ActedBy $by): ReimbursementRequest|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($request, $reason, $by): ReimbursementRequest {
                $locked = ReimbursementRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
                if ($locked->ended_as !== ReimbursementRequestEnd::Approved || $locked->earning_id === null) {
                    throw new ReimbursementRefused(self::ended('void', $locked->ended_as === null ? 'waiting' : $locked->ended_as->value));
                }
                $line = InstructorEarning::query()->whereKey($locked->earning_id)->firstOrFail();
                $voided = $this->earnings->voidReimbursement($line, $reason, $by);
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
     */
    private function announceEnd(HookName $hook, ReimbursementRequest $request): void
    {
        $this->announce(
            $hook,
            $request,
            (string) Person::query()->whereKey($request->person_id)->value('public_id'),
            (string) Event::query()->whereKey($request->event_id)->value('public_id'),
        );
    }

    /**
     * Announce a hook of a request.
     *
     * @param  HookName  $hook  The hook.
     * @param  ReimbursementRequest  $request  The request.
     * @param  string  $personId  The public id of the instructor who asked.
     * @param  string  $eventId  The class's public id.
     */
    private function announce(HookName $hook, ReimbursementRequest $request, string $personId, string $eventId): void
    {
        $this->hooks->announce($hook, [
            'reimbursementRequestId' => $request->public_id,
            'personId' => $personId,
            'eventId' => $eventId,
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
