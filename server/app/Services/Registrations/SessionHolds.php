<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Enums\Purchases\PurchaseState;
use App\Models\Purchases\Purchase;
use App\Models\Sessions\Session;
use App\Services\Purchases\Purchases;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Purchases\PurchaseView;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;

/**
 * The purchases of seats at a session, as an admin sees and ends them (EVT-6, SEC-13): each
 * one's seats, since and until when it holds them, and whether it is being paid; and letting one go, so its
 * seats are free at once. Where each stands is worked out when asked, as the purchases part works it out.
 */
final readonly class SessionHolds
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a hold is let go in. Its default connection
     *                                                    is asked at each call.
     * @param  Purchases  $purchases  What stands open, a purchase as read, and its cancel.
     * @param  CursorPager  $pager  Pages the list.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Purchases $purchases,
        private CursorPager $pager,
        private LoggerInterface $log,
    ) {}

    /**
     * One page of the purchases of seats at a session in one state, newest first.
     *
     * @param  Session  $session  The session.
     * @param  PurchaseState  $state  The state.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<PurchaseView>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Session $session, PurchaseState $state, PageRequest $page): Page|Refusal
    {
        $open = $this->purchases->openNow()->select('purchases.id');
        $query = match ($state) {
            PurchaseState::Open => $this->purchases->openNow(),
            PurchaseState::Unfulfilled => Purchase::query()->whereNotNull('purchases.unfulfilled_reason'),
            PurchaseState::Completed => Purchase::query()->whereNull('purchases.unfulfilled_reason')->whereNotNull('purchases.completed_at'),
            PurchaseState::Canceled => Purchase::query()->whereNull('purchases.unfulfilled_reason')->whereNull('purchases.completed_at')->whereNotNull('purchases.canceled_at'),
            PurchaseState::Expired => Purchase::query()->whereNull('purchases.unfulfilled_reason')->whereNull('purchases.completed_at')->whereNull('purchases.canceled_at')->whereNotIn('purchases.id', $open),
        };
        $query->join('session_purchases', 'session_purchases.purchase_id', '=', 'purchases.id')
            ->where('session_purchases.session_id', $session->id)
            ->select('purchases.*')->orderByDesc('purchases.id');

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;
        /** @var Page<Purchase>|Refusal $read */
        $read = $this->pager->page($paged, $page);
        if ($read instanceof Refusal) {
            return $read;
        }

        return $read->withItems(array_map($this->purchases->view(...), $read->items));
    }

    /**
     * A purchase of seats at a session, by its id; null where it names none of that session's.
     *
     * @param  Session  $session  The session.
     * @param  string  $purchaseId  The purchase's public id.
     */
    public function find(Session $session, string $purchaseId): ?Purchase
    {
        return Purchase::query()->join('session_purchases', 'session_purchases.purchase_id', '=', 'purchases.id')
            ->where('session_purchases.session_id', $session->id)->where('purchases.public_id', $purchaseId)
            ->select('purchases.*')->first();
    }

    /**
     * Let a hold go, as an admin, under the session's lock and then the purchase's, the order every path that
     * takes a seat keeps: its seats are free at once and what was typed is deleted. One not open is
     * answered as it stands.
     *
     * @param  Session  $session  The session.
     * @param  Purchase  $purchase  One of its purchases of seats.
     * @return PurchaseView|Refusal A refusal with code `paymentUnderWay` while a charge for it is not settled.
     */
    public function letGo(Session $session, Purchase $purchase): PurchaseView|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($session, $purchase): PurchaseView|Refusal {
            Session::query()->whereKey($session->id)->lockForUpdate()->first();
            $canceled = $this->purchases->cancel($purchase);
            if (! $canceled instanceof Refusal) {
                $this->log->info('An admin let a hold of seats go', ['purchaseId' => $purchase->public_id, 'sessionId' => $session->public_id]);
            }

            return $canceled;
        });
    }
}
