<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching\Pay;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /portal/teaching/pay`: Your pay, the signed-in instructor's own pay (docs/design.md INS-7), linked
 * from the head of Teaching. Every read names the person signed in, and no address names another, so an
 * instructor reads their own pay alone. At the top, three figures from `readPersonInstructorPay`: what
 * waits for approval, what is approved and not paid, and what was paid in the year chosen, each the
 * server's amount for each currency, with the year chooser: this year, where the organization is, and
 * the four before it (`year`; any other value is this year). Then the person's lines
 * (`listPersonInstructorEarnings`), a page at a time in the server's order, each with its class, what it
 * was worked from, its amount and its status; the classes they taught in the year
 * (`listPersonTaughtEvents`), each meeting with its scheduled times and, for a class paid by the hours
 * taught, the times they recorded, and what the class's lines earned, are approved and are paid; and their
 * payments (`listPersonInstructorPayments`); and their reimbursement requests (`listPersonReimbursementRequests`,
 * INS-12), each with its class, leading to the class's card, the amount, what it was for, where it stands and
 * the treasurer's reason. Each class taught leads to its card too, where a reimbursement is asked for. Each list
 * pages by a cursor of its own, so one pages apart
 * from the others. A read the API refuses says so in its card, and the rest is drawn. A person who never
 * taught is shown the page with its lists empty.
 *
 * The year chooser redraws the figures and the classes in place ({@see self::YEAR}); a list's pager
 * redraws that list. Ask about this on a line opens its form in a modal ({@see ShowAskAboutEarning}),
 * which redraws the lines when it closes ({@see self::EARNINGS}).
 */
final readonly class ShowPay
{
    /** The page's title. */
    public const string TITLE = 'Your pay';

    /** The part of the three figures and the year chooser. */
    public const string FIGURES = 'payFigures';

    /** The part of the person's lines, which Ask about this and its pager redraw. */
    public const string EARNINGS = 'payEarnings';

    /** The part of the classes taught in the year. */
    public const string TAUGHT = 'payTaught';

    /** The part of the payments. */
    public const string PAYMENTS = 'payPayments';

    /** The part of the reimbursement requests. */
    public const string REIMBURSEMENTS = 'payReimbursements';

    /** The query field of the page of reimbursement requests. */
    public const string REIMBURSEMENTS_CURSOR = 'reimbursementsCursor';

    /** The parts the year chooser redraws: the figures, whose third is the year's, and the classes of the year. */
    public const string YEAR = self::FIGURES.' '.self::TAUGHT;

    /** The query field of the year chosen. */
    public const string YEAR_FIELD = 'year';

    /** The query field of the page of lines. */
    public const string CURSOR = 'cursor';

    /** The query field of the page of classes taught. */
    public const string TAUGHT_CURSOR = 'classesCursor';

    /** The query field of the page of payments. */
    public const string PAYMENTS_CURSOR = 'paymentsCursor';

    /** How many years the chooser offers: this one and the four before it. */
    public const int YEARS = 5;

    /** How many rows each list reads at a time. */
    public const int PAGE = 25;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Who is signed in.
     * @param  PortalAnswers  $answers  The page when who is calling cannot be read.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  OrganizationTime  $time  The organization's time zone.
     * @param  ClockInterface  $clock  Now, for this year.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private RefusalsForPeople $refusals,
        private OrganizationTime $time,
        private ClockInterface $clock,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the year and each list's cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->answers->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $personId = $token->person->id;
        $zone = $this->time->zone();
        $years = $this->years($zone);
        $year = self::chosen($request, $years);
        $cursor = FormInput::query($request, self::CURSOR);
        $askedFigures = $this->pool->readPersonInstructorPay($personId, $year);
        $askedEarnings = $this->pool->listPersonInstructorEarnings($personId, null, $cursor, self::PAGE, returnTotalSize: true);
        $askedTaught = $this->pool->listPersonTaughtEvents($personId, $year, FormInput::query($request, self::TAUGHT_CURSOR), self::PAGE, returnTotalSize: true);
        $askedPayments = $this->pool->listPersonInstructorPayments($personId, FormInput::query($request, self::PAYMENTS_CURSOR), self::PAGE, returnTotalSize: true);
        $askedRequests = $this->pool->listPersonReimbursementRequests($personId, cursor: FormInput::query($request, self::REIMBURSEMENTS_CURSOR), limit: self::PAGE, returnTotalSize: true);
        $figures = $askedFigures->answer();
        $earnings = $askedEarnings->answer();
        $taught = $askedTaught->answer();
        $payments = $askedPayments->answer();
        $requests = $askedRequests->answer();
        $read = [];
        foreach ($earnings instanceof Refusal ? [] : $earnings->items as $line) {
            $read[$line->id] = $line;
        }

        return new Response($this->views->make('portal.teaching.pay.show', [
            'title' => self::TITLE,
            'zone' => $zone,
            'years' => $years,
            'year' => $year,
            'figures' => $figures instanceof Refusal ? null : $figures,
            'figuresRefused' => $figures instanceof Refusal ? $this->refusals->forPerson($figures, 'readPersonInstructorPay') : null,
            'earnings' => $earnings instanceof Refusal ? null : $earnings,
            'read' => $read,
            'earningsRefused' => $earnings instanceof Refusal ? $this->refusals->forPerson($earnings, 'listPersonInstructorEarnings') : null,
            'taught' => $taught instanceof Refusal ? null : $taught,
            'taughtRefused' => $taught instanceof Refusal ? $this->refusals->forPerson($taught, 'listPersonTaughtEvents') : null,
            'payments' => $payments instanceof Refusal ? null : $payments,
            'paymentsRefused' => $payments instanceof Refusal ? $this->refusals->forPerson($payments, 'listPersonInstructorPayments') : null,
            'requests' => $requests instanceof Refusal ? null : $requests,
            'requestsRefused' => $requests instanceof Refusal ? $this->refusals->forPerson($requests, 'listPersonReimbursementRequests') : null,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }

    /**
     * The years the chooser offers, this year first, where the organization is.
     *
     * @param  \DateTimeZone  $zone  The organization's zone.
     * @return list<int>
     */
    private function years(\DateTimeZone $zone): array
    {
        $now = (int) \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($zone)->format('Y');

        return array_map(static fn (int $back): int => $now - $back, range(0, self::YEARS - 1));
    }

    /**
     * The year the query chose, where it is one the chooser offers; this year otherwise.
     *
     * @param  Request  $request  The request.
     * @param  list<int>  $years  The years offered, this year first.
     */
    public static function chosen(Request $request, array $years): int
    {
        $asked = FormInput::query($request, self::YEAR_FIELD);
        $year = $asked !== null && preg_match('/^\d{4}$/', $asked) === 1 ? (int) $asked : null;

        return $year !== null && in_array($year, $years, true) ? $year : $years[0];
    }
}
