<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiPool;
use App\ApiClient\InstructorEarning;
use App\ApiClient\InstructorPaymentDue;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Reimbursements\ReimbursementsTabs;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/instructorPay/instructors/{personId}/payment`: Record payment, from a card of the Approved
 * tab (docs/design.md INS-6, recordInstructorPayment), offered to a person who may manage instructor pay:
 * the lines ticked on the card (`earnings`, sent by the card's form), each with its amount, as the server
 * answers what the instructor is owed, and how it was paid, its reference, the day it was paid, today to
 * start with, and a note. The amount is the server's to work out from the lines, so the form shows no
 * total. A line ticked that is no longer owed is left out; where none is still owed (a payment of them
 * recorded by an answer that did not arrive, or by another treasurer), the page says so and leads to the
 * Paid tab, and offers no form. It reads what is owed once. A modal shows it; it is a page of its own
 * with script off. Opened from the To pay tab of the page Reimbursements, for a person's reimbursement lines
 * (PAY-75), it goes back there.
 */
final readonly class ShowRecordInstructorPayment
{
    /** The form's name on its page. */
    public const string FORM = 'instructorPayment';

    /** The query field that carries the lines ticked. */
    public const string LINES = 'earnings';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  OrganizationTime  $organization  Today, where the organization is.
     * @param  ClockInterface  $clock  Now.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private IdempotencyKeys $keys,
        private AdminAnswers $pages,
        private OrganizationTime $organization,
        private ClockInterface $clock,
        private Factory $views,
    ) {}

    /**
     * The lines a request names, by the query field the card's boxes send.
     *
     * @param  Request  $request  The request.
     * @return list<string>
     */
    public static function linesOf(Request $request): array
    {
        $sent = $request->query->all()[self::LINES] ?? [];

        return is_array($sent) ? array_values(array_unique(array_filter($sent, is_string(...)))) : [];
    }

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the lines ticked in its query.
     * @param  string  $personId  The instructor, from the path.
     *
     * @throws NotFoundHttpException For an instructor who is owed nothing, asked with no line ticked.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $unopened = $this->pages->unlessRoleGives('recordInstructorPayment', InstructorPayTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $due = $this->pool->listInstructorPaymentsDue()->answer();
        if ($due instanceof Refusal) {
            return $this->pages->refusedPage($due, 'listInstructorPaymentsDue', InstructorPayTabs::TITLE);
        }
        $ticked = array_flip(self::linesOf($request));
        $theirs = array_values(array_filter($due->items, static fn (InstructorPaymentDue $owed): bool => $owed->instructor->id === $personId));
        if ($theirs === [] && $ticked === []) {
            throw new NotFoundHttpException;
        }
        $owed = $theirs === [] ? null : array_find($theirs, static fn (InstructorPaymentDue $item): bool => array_any($item->earnings, static fn (InstructorEarning $line): bool => isset($ticked[$line->id]))) ?? $theirs[0];

        return new Response($this->views->make('admin.instructorPay.recordPayment', [
            'owed' => $owed,
            'personId' => $personId,
            'ticked' => $ticked !== [],
            'lines' => $owed === null ? [] : array_values(array_filter($owed->earnings, static fn (InstructorEarning $line): bool => isset($ticked[$line->id]))),
            'today' => \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($this->organization->zone())->format('Y-m-d'),
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
            'fromReimbursements' => ReimbursementsTabs::fromReimbursements($request),
        ])->render());
    }
}
