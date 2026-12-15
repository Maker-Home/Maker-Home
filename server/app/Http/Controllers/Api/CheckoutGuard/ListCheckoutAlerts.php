<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\CheckoutGuard;

use App\Contracts\People\PersonRepository;
use App\Enums\CheckoutGuard\CheckoutGuardSource;
use App\Enums\CheckoutGuard\CheckoutGuardThreshold;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\CheckoutGuard\CheckoutAlert;
use App\Http\Resources\CheckoutGuard\CheckoutAlertList;
use App\Http\Resources\Reference;
use App\Services\CheckoutGuard\CheckoutAttemptCounts;
use App\Services\CheckoutGuard\CheckoutConditions;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * List the checkout guard's alerts (docs/design.md SEC-12, W-69): the count of every public form together
 * once it reaches the challenge's number, and each source at its own number of declines or starts, the
 * one counted last first, so an admin can block a range, suspend an account and review what got through.
 *
 * It reads the guard's window, and while a pause the guard made by itself holds, from the start of the
 * window in which that pause began, so the sources that made it are found however late an admin comes.
 * An address, a link and a session are named; an email address and a payment method are kept only as
 * fingerprints, and are listed by type alone; a signed-in payer is a reference, given as every reference
 * to a person is (SEC-10).
 */
final readonly class ListCheckoutAlerts
{
    /**
     * @param  CheckoutAttemptCounts  $counts  The counts.
     * @param  CheckoutConditions  $conditions  The numbers and the window.
     * @param  PersonRepository  $people  The payers named.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private CheckoutAttemptCounts $counts,
        private CheckoutConditions $conditions,
        private PersonRepository $people,
        private ClockInterface $clock,
    ) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @return CheckoutAlertList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): CheckoutAlertList|Refusal
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $page = $this->counts->reached(
            $this->conditions->sourceDeclines(),
            $this->conditions->sourceStarts(),
            $this->conditions->challengeDeclines(),
            $this->conditions->listedFrom($now),
            $request->page(),
        );
        if ($page instanceof Refusal) {
            return $page;
        }
        $pauseAt = $this->conditions->pauseDeclines();
        $items = [];
        foreach ($page->items as $row) {
            $source = CheckoutGuardSource::from((string) $row->source_type);
            $declines = (int) $row->declines;
            $reached = $source !== CheckoutGuardSource::AllTogether
                ? CheckoutGuardThreshold::OwnNumber
                : ($declines >= $pauseAt ? CheckoutGuardThreshold::PauseNumber : CheckoutGuardThreshold::ChallengeNumber);
            $items[] = new CheckoutAlert(
                $source,
                $source->shown() ? (string) $row->source_key : null,
                $source === CheckoutGuardSource::Payer ? $this->payer((string) $row->source_key) : null,
                (int) $row->starts,
                (int) $row->attempts,
                $declines,
                $reached,
                CarbonImmutable::parse((string) $row->first_at)->utc(),
                CarbonImmutable::parse((string) $row->last_at)->utc(),
            );
        }

        return new CheckoutAlertList($items, $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }

    /**
     * The payer counted, as the person kept where they were merged into another; the answer leaves them
     * out where the caller is not signed in.
     *
     * @param  string  $personId  The payer's public id, as counted.
     */
    private function payer(string $personId): ?Reference
    {
        $person = $this->people->find($this->people->resolveMergedIds([$personId])[$personId] ?? $personId);

        return $person === null ? null : Reference::of($person);
    }
}
