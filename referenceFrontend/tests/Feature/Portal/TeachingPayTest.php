<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Teaching\Pay\ShowPay;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * Your pay, the instructor's own page of pay (docs/design.md INS-7), with the client faked: the three
 * figures, each the server's amount for each currency, and the year chooser redrawing them and the
 * classes in place; the lines' columns and each status; the classes taught, with times for a timed class, "Not recorded"
 * for a time missing and no time columns for a class not timed; the payments; and a person who never
 * taught.
 */
final class TeachingPayTest extends PortalTestCase
{
    /** The page. */
    private const string PAGE = '/portal/teaching/pay';

    /** Now, for every test: noon of today, where the organization is. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->api->fallback('GET', $this->path('instructorEarnings'), 200, A::list([]));
    }

    /**
     * The person's paths on the API.
     *
     * @param  string  $what  The list or read under the person.
     */
    private function path(string $what): string
    {
        return '/api/v1/people/'.$this->personId.'/'.$what;
    }

    /**
     * Script the page's four reads, each as given or empty.
     *
     * @param  array<string, mixed>  $figures  What readPersonInstructorPay answers, over nothing in each.
     * @param  list<array<string, mixed>>  $earnings  The lines.
     * @param  list<array<string, mixed>>  $taught  The classes taught.
     * @param  list<array<string, mixed>>  $payments  The payments.
     * @param  ?string  $nextLines  The cursor of the next page of lines; null for one page.
     * @param  list<array<string, mixed>>  $requests  The reimbursement requests.
     */
    private function scriptPage(array $figures = [], array $earnings = [], array $taught = [], array $payments = [], ?string $nextLines = null, array $requests = []): void
    {
        $this->api->answer('GET', $this->path('instructorPay'), 200, ['etag' => '"r5f1e0c2d9a7b4e6c8d3f2a1b0c9e8d7f"', 'waiting' => [], 'due' => [], 'paidInYear' => [], 'reimbursedInYear' => [], ...$figures]);
        $this->api->answer('GET', $this->path('reimbursementRequests'), 200, A::list($requests));
        $this->api->answer('GET', $this->path('instructorEarnings'), 200, A::list($earnings, $nextLines));
        $this->api->answer('GET', $this->path('taughtEvents'), 200, A::list($taught));
        $this->api->answer('GET', $this->path('instructorPayments'), 200, A::list($payments));
    }

    /**
     * An amount in US dollars, or another currency.
     *
     * @param  int  $amount  Minor units.
     * @param  string  $currency  The currency.
     * @return array{amount: int, currency: string}
     */
    private static function money(int $amount, string $currency = 'USD'): array
    {
        return ['amount' => $amount, 'currency' => $currency];
    }

    /**
     * A line of the person's, as the API answers it: a flat fee for the class, waiting.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $fields  Fields that differ.
     * @return array<string, mixed>
     */
    private function line(string $word, array $fields = []): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r91c30ed2c256cead759f76098cbf1808"',
            'instructor' => ['id' => $this->personId, 'etag' => '"ra33ef4ca9329b9befdf9a64125d23e8b"', 'name' => 'Sample Member'],
            'event' => ['id' => A::id('laser'), 'etag' => '"r9a4cfdac4cd7fa46222704ff9bbe008e"', 'name' => 'Laser engraver basics'],
            'reimbursementRequest' => null,
            'type' => 'pay',
            'amount' => self::money(5000),
            'corrects' => null,
            'reason' => null,
            'facts' => [
                'terms' => ['type' => 'flat', 'amount' => self::money(5000), 'per' => 'class', 'hours' => null, 'percent' => null, 'materialsFeeCounts' => null],
                'meetings' => 1, 'scheduledSeconds' => 10800, 'taughtSeconds' => 10800, 'headCount' => 6, 'feesCollected' => self::money(24000), 'percent' => 100,
            ],
            'status' => 'waiting',
            'payment' => null,
            ...$fields,
        ];
    }

    /**
     * A meeting of a class taught, three hours from ten, some days ago.
     *
     * @param  string  $word  The word its id is made from.
     * @param  ?string  $started  When the person started it, as a time of that day; null for not recorded.
     * @param  ?string  $stopped  When the person stopped it, as a time of that day; null for not recorded.
     * @return array<string, mixed>
     */
    private function meeting(string $word, ?string $started = null, ?string $stopped = null): array
    {
        $day = $this->now->modify('-3 days')->setTime(10, 0);

        return [
            'meetingId' => A::id($word),
            'scheduledStartsAt' => $day->format(DATE_ATOM),
            'scheduledEndsAt' => $day->setTime(13, 0)->format(DATE_ATOM),
            'startedAt' => $started === null ? null : $day->modify($started)->format(DATE_ATOM),
            'stoppedAt' => $stopped === null ? null : $day->modify($stopped)->format(DATE_ATOM),
        ];
    }

    /**
     * The query of the last call the page made to one of the person's reads.
     *
     * @param  string  $what  The list or read under the person.
     * @return array<string, mixed>
     */
    private function lastQuery(string $what): array
    {
        $last = array_last($this->api->callsTo('GET', $this->path($what)));
        self::assertNotNull($last, 'The page read '.$what.'.');

        return $last['query'];
    }

    public function test_the_three_figures_are_the_servers_each_currency_apart_and_the_year_chooser_redraws_them_and_the_classes_in_place(): void
    {
        $year = (int) $this->now->format('Y');
        $this->signInAsMember();
        $this->scriptPage(['waiting' => [self::money(5000), self::money(700, 'EUR')], 'due' => [self::money(-2000)], 'paidInYear' => []]);

        $page = $this->get(self::PAGE);

        self::assertPortalPage($page);
        $page->assertSeeInOrder(['Your pay', 'Waiting for approval', '$50.00, €7.00', 'Approved, not paid', '-$20.00', 'Paid in '.$year, 'Nothing']);
        $this->assertSame((string) $year, (string) $this->lastQuery('instructorPay')['year']);
        $html = (string) $page->getContent();
        preg_match_all('/<option value="(\d{4})"/', $html, $offered);
        $this->assertSame(array_map('strval', range($year, $year - 4)), $offered[1]);
        $page->assertSee('data-mh-target="'.ShowPay::YEAR.'"', false);

        $this->drawAfresh();
        $this->signInAsMember();
        $this->scriptPage(['paidInYear' => [self::money(12500)]]);
        $redrawn = (string) $this->get(self::PAGE.'?year='.($year - 2), InPlace::read(ShowPay::YEAR))->assertOk()->getContent();
        $parts = InPlace::parts($redrawn, ShowPay::YEAR);
        $this->assertStringContainsString('Paid in '.($year - 2), $parts[ShowPay::FIGURES]);
        $this->assertStringContainsString('$125.00', $parts[ShowPay::FIGURES]);
        $this->assertStringContainsString('Classes taught in '.($year - 2), $parts[ShowPay::TAUGHT]);
        $this->assertSame((string) ($year - 2), (string) $this->lastQuery('instructorPay')['year']);
        $this->assertSame((string) ($year - 2), (string) $this->lastQuery('taughtEvents')['year']);

        $this->drawAfresh();
        $this->signInAsMember();
        $this->scriptPage();
        $this->get(self::PAGE.'?year='.($year - 9))->assertOk()->assertSee('Paid in '.$year);
    }

    public function test_each_line_shows_its_class_what_it_was_worked_from_its_amount_and_its_status(): void
    {
        $this->signInAsMember();
        $this->scriptPage([], [
            $this->line('waits'),
            $this->line('approved', ['status' => 'approved']),
            $this->line('paid', ['status' => 'paid', 'payment' => ['id' => A::id('payment'), 'etag' => '"re7f5d48339648b263ad8676a7db61fbc"', 'paidOn' => $this->now->format('Y-m-d')]]),
        ], [], [], 'nextLines');

        $page = $this->get(self::PAGE);

        $page->assertSeeInOrder(['Class', 'Worked from', 'Amount', 'Status',
            'Laser engraver basics', 'Flat fee: $50.00 for the class', '$50.00', 'Waiting',
            'Approved', 'Paid '.$this->now->format('j M Y')]);
        $page->assertSee('href="http://localhost/portal/teaching/pay?cursor=nextLines" rel="next" data-testid="nextPage" data-mh-target="'.ShowPay::EARNINGS.'"', false);
        $this->assertSame('25', (string) $this->lastQuery('instructorEarnings')['limit']);
    }

    public function test_the_classes_taught_show_the_times_of_a_timed_class_not_recorded_where_none_and_no_time_columns_for_a_class_not_timed(): void
    {
        $this->signInAsMember();
        $this->scriptPage([], [], [
            ['etag' => '"rcad7c305acafed1b278a96e1c267037a"', 'event' => ['id' => A::id('hourly'), 'etag' => '"ra6e25ca21c1a81951d9a548748d0fd89"', 'name' => 'Welding one'], 'timed' => true,
                'meetings' => [$this->meeting('first', '+5 minutes', '+3 hours 10 minutes'), $this->meeting('second', '+2 minutes')],
                'earned' => [self::money(7500)], 'approved' => [self::money(7500)], 'paid' => [self::money(5000)]],
            ['etag' => '"r7b39b9eb91aef2a47f5c783a5462f2f4"', 'event' => ['id' => A::id('flat'), 'etag' => '"rcce405e9ac8b8bef5e13e8ef268e54f4"', 'name' => 'Laser engraver basics'], 'timed' => false,
                'meetings' => [$this->meeting('third')], 'earned' => [self::money(5000)], 'approved' => [], 'paid' => []],
        ]);

        $page = $this->get(self::PAGE);

        $day = $this->now->modify('-3 days');
        $page->assertSeeInOrder(['Welding one', 'Meeting', 'Scheduled', 'Started', 'Ended',
            $day->format('D j M Y'), '10:00 am to 1:00 pm', '10:05 am', '1:10 pm',
            '10:02 am', 'Not recorded. The scheduled time stands.',
            'Earned', '$75.00', 'Approved so far', '$75.00', 'Paid so far', '$50.00',
            'Laser engraver basics', 'Earned', '$50.00', 'Approved so far', 'Nothing', 'Paid so far', 'Nothing']);
        $document = HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR);
        [$timed, $flat] = iterator_to_array($document->querySelectorAll('[data-testid="taughtClass"]'));
        $this->assertCount(2, $timed->querySelectorAll('[data-testid="meetingStarted"]'));
        $this->assertStringNotContainsString('Started', (string) $flat->textContent);
        $this->assertStringNotContainsString('Ended', (string) $flat->textContent);
    }

    public function test_the_payments_show_the_date_paid_the_method_the_reference_and_the_amount(): void
    {
        $this->signInAsMember();
        $payment = [
            'id' => A::id('payment'),
            'etag' => '"re7f5d48339648b263ad8676a7db61fbc"', 'instructor' => ['id' => $this->personId, 'etag' => '"ra33ef4ca9329b9befdf9a64125d23e8b"', 'name' => 'Sample Member'], 'method' => 'check', 'reference' => '1042',
            'paidOn' => $this->now->format('Y-m-d'), 'note' => null, 'amount' => self::money(7500), 'earnings' => [], 'recordedAt' => A::MOMENT,
            'recordedBy' => null, 'recordedByIntegrationKey' => null, 'void' => null,
        ];
        $voided = ['id' => A::id('voided'), 'etag' => '"re75812e746c518081bd7c09d5815308f"', 'method' => 'cash', 'reference' => null, 'amount' => self::money(2000),
            'void' => ['reason' => 'Recorded twice.', 'voidedAt' => A::MOMENT, 'voidedBy' => null, 'voidedByIntegrationKey' => null]] + $payment;
        $this->scriptPage([], [], [], [$payment, $voided]);

        $page = $this->get(self::PAGE);

        $page->assertSeeInOrder(['Date paid', 'Method', 'Reference', 'Amount', $this->now->format('j M Y'), 'Check', '1042', '$75.00', 'Voided', 'Cash', '—', '$20.00']);
        $page->assertDontSee('Recorded twice.');
    }

    public function test_a_person_who_never_taught_is_shown_the_page_with_its_lists_empty(): void
    {
        $this->signInAsMember();
        $this->scriptPage();

        $page = $this->get(self::PAGE);

        self::assertPortalPage($page);
        $page->assertSee('You have no earnings yet.')->assertSee('No classes taught in '.$this->now->format('Y').'.')->assertSee('No payments made to you yet.');
        $page->assertDontSee('data-testid="cursorPages"', false);
    }

    public function test_a_reimbursement_reads_its_type_the_paid_figure_names_the_reimbursed_part_and_each_class_and_request_leads_to_its_card(): void
    {
        $this->signInAsMember();
        $request = [
            'id' => A::id('asked'), 'etag' => '"r2b1f0a9c8d7e6f5a4b3c2d1e0f9a8b7c"',
            'person' => ['id' => $this->personId, 'etag' => '"ra33ef4ca9329b9befdf9a64125d23e8b"', 'name' => 'Sample Member'],
            'event' => ['id' => A::id('laser'), 'etag' => '"r9a4cfdac4cd7fa46222704ff9bbe008e"', 'name' => 'Laser engraver basics'],
            'amount' => self::money(4250), 'description' => 'Plywood and glue', 'method' => 'paidOut', 'receipts' => [], 'state' => 'declined', 'createdAt' => A::MOMENT, 'endedAt' => A::MOMENT,
            'reason' => 'The receipt is for a personal purchase.', 'approvedAmount' => null, 'earning' => null, 'credit' => null, 'paid' => false, 'voidable' => false, 'endedByIntegrationKey' => null, 'instructorPayment' => null,
        ];
        $this->scriptPage(['paidInYear' => [self::money(6250)], 'reimbursedInYear' => [self::money(1250)]], [
            $this->line('back', ['etag' => '"r3eb975d3901e2f70aeacf12e25e239a8"', 'type' => 'reimbursement', 'amount' => self::money(1250), 'facts' => null, 'status' => 'approved']),
        ], [
            ['etag' => '"r7b39b9eb91aef2a47f5c783a5462f2f4"', 'event' => ['id' => A::id('flat'), 'etag' => '"rcce405e9ac8b8bef5e13e8ef268e54f4"', 'name' => 'Laser engraver basics'], 'timed' => false,
                'meetings' => [$this->meeting('third')], 'earned' => [self::money(5000)], 'approved' => [], 'paid' => []],
        ], [], null, [$request]);

        $page = $this->get(self::PAGE);

        $page->assertSeeInOrder(['Paid in', '$62.50', 'of which reimbursements', '$12.50']);
        $page->assertSeeInOrder(['Type', 'Laser engraver basics', 'Reimbursement', 'Paid back against a receipt', '$12.50', 'Approved']);
        $page->assertSee('href="http://localhost/portal/teaching/'.A::id('flat').'" data-testid="taughtClassLink"', false);
        $page->assertSeeInOrder(['Reimbursements', 'Laser engraver basics', '$42.50', 'Plywood and glue', 'Declined', 'The receipt is for a personal purchase.']);
    }
}
