<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Models\InstructorPay\InstructorPayment;
use App\Models\People\Person;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads the payments to instructors (docs/design.md INS-6): one by its id and a page of them, the newest
 * day paid first, voided ones among them. While the migration that adds the tables is pending, there are
 * none.
 */
final readonly class InstructorPaymentReader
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
    public function find(string $publicId): ?InstructorPayment
    {
        if (! $this->tables->paymentsAreThere()) {
            return null;
        }

        return InstructorPayment::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of payments, the newest day paid first, and the newest recorded first within a day.
     *
     * @param  ?string  $personId  The instructor's public id; null for every one.
     * @param  ?string  $paidFrom  The first day paid, `Y-m-d`; null for no first day.
     * @param  ?string  $paidUntil  The last day paid, `Y-m-d`; null for no last day.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<InstructorPayment>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(?string $personId, ?string $paidFrom, ?string $paidUntil, PageRequest $page): Page|Refusal
    {
        if (! $this->tables->paymentsAreThere()) {
            return new Page([], null);
        }
        $query = InstructorPayment::query()->orderByDesc('paid_on')->orderByDesc('id');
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

        /** @var Page<InstructorPayment>|Refusal */
        return $this->pager->page($paged, $page);
    }
}
