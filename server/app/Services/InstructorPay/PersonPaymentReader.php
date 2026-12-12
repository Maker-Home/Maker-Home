<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Models\InstructorPay\PersonPayment;
use App\Models\InstructorPay\PersonPaymentVoid;
use App\Models\People\Person;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads the person payments (docs/design.md INS-6): one by its id and a page of them, the newest
 * day paid first, voided ones among them. While the migration that adds the tables is pending, there are
 * none.
 */
final readonly class PersonPaymentReader
{
    /**
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     * @param  CursorPager  $pager  Pages the list and seals its cursors.
     */
    public function __construct(
        private PayArrangementTables $tables,
        private CursorPager $pager,
    ) {}

    /**
     * One payment, by its public id; null for none.
     *
     * @param  string  $publicId  The id.
     */
    public function find(string $publicId): ?PersonPayment
    {
        if (! $this->tables->paymentsAreThere()) {
            return null;
        }

        return PersonPayment::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of payments, the newest day paid first, and the newest recorded first within a day.
     *
     * @param  ?string  $personId  The instructor's public id; null for every one.
     * @param  ?string  $paidFrom  The first day paid, `Y-m-d`; null for no first day.
     * @param  ?string  $paidUntil  The last day paid, `Y-m-d`; null for no last day.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<PersonPayment>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(?string $personId, ?string $paidFrom, ?string $paidUntil, PageRequest $page): Page|Refusal
    {
        if (! $this->tables->paymentsAreThere()) {
            return Page::empty($page);
        }
        $query = PersonPayment::query()->orderByDesc('paid_on')->orderByDesc('id');
        if ($personId !== null) {
            $query->whereIn('person_id', Person::query()->where('public_id', $personId)->select('id'));
        }
        if ($paidFrom !== null) {
            $query->where('paid_on', '>=', $paidFrom);
        }
        if ($paidUntil !== null) {
            $query->where('paid_on', '<=', $paidUntil);
        }

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<PersonPayment>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * The payments paid on the days of a period that stood at a moment, the oldest day paid first
     * (docs/design.md INS-6, REP-2): recorded by then, and with no void recorded by then.
     *
     * @param  string  $from  The first day paid, `Y-m-d`.
     * @param  string  $to  The last day paid, `Y-m-d`.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return Builder<PersonPayment>
     */
    public function standingAt(string $from, string $to, \DateTimeImmutable $at): Builder
    {
        $moment = $at->format('Y-m-d H:i:s.uP');

        return PersonPayment::query()->whereBetween('paid_on', [$from, $to])->where('created_at', '<=', $moment)
            ->whereNotIn('id', PersonPaymentVoid::query()->where('created_at', '<=', $moment)->select('person_payment_id'))
            ->orderBy('paid_on')->orderBy('id');
    }
}
