<?php

declare(strict_types=1);

namespace Tests\Feature\Links;

use App\Http\Controllers\Public\Registrations\ShowRegistrationPass;
use Carbon\CarbonImmutable;
use Illuminate\Session\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;

/**
 * The class pass's page (docs/design.md EVT-33, EVT-35), with the client faked: it reads the event the
 * query names, as anyone reads it, and draws its title, each meeting and where it is held, with the
 * holder the pass is drawn in, what to do with it, Print and the line about a newer pass, the same signed
 * in or not; with no event, a malformed one or one refused it draws the pass with no facts; a class
 * canceled or over says the pass opens nothing and draws no code and no Print; a moved class says the
 * pass works at the new times; the page sends no referrer and is not kept as the previous address. And
 * public/assets/pass.js holds no call that sends anything.
 */
final class RegistrationPassTest extends PortalTestCase
{
    private string $eventId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->eventId = A::id('event');
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function signedIn(): array
    {
        return ['not signed in' => [false], 'signed in' => [true]];
    }

    #[DataProvider('signedIn')]
    public function test_the_page_draws_the_class_and_the_pass_the_same_signed_in_or_not(bool $signedIn): void
    {
        if ($signedIn) {
            $this->signInAsMember();
        }
        $this->scriptEvent([], 2);

        $page = $this->get('/registrations/pass?event='.$this->eventId);

        $page->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7);
        $page->assertSeeInOrder([ShowRegistrationPass::TITLE, 'Sample class',
            $starts->format('D j F').', 2:00 pm to 4:00 pm', $starts->addDays(7)->format('D j F').', 2:00 pm to 4:00 pm', 'Area one',
            'id="passCode"', 'Turn on JavaScript to show your pass.', 'This link is not complete. Open the link in your confirmation email again.',
            ShowRegistrationPass::SHOW_IT, 'Print</button>', ShowRegistrationPass::NEWEST], false);
        $page->assertSee('/assets/pass.js?v=', false)->assertSee('/assets/vendor/qrcode-generator/qrcode.js?v=', false)->assertSee('/assets/pass.css?v=', false);
        $page->assertDontSee(ShowRegistrationPass::NO_DETAILS)->assertDontSee(ShowRegistrationPass::MOVED);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/events/'.$this->eventId));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function noEvent(): array
    {
        return ['no event' => [''], 'a malformed event' => ['?event=not-an-id'], 'an event the server refuses' => ['?event=REFUSED']];
    }

    #[DataProvider('noEvent')]
    public function test_without_an_event_it_can_read_the_page_draws_the_pass_with_no_facts(string $query): void
    {
        $refused = A::id('refused');
        $this->api->respond('GET', '/api/v1/events/'.$refused, 404, A::refusal('notFound', 'There is no such event.'));

        $page = $this->get('/registrations/pass'.str_replace('REFUSED', $refused, $query));

        $page->assertOk()->assertSeeInOrder([ShowRegistrationPass::TITLE, ShowRegistrationPass::NO_DETAILS, 'id="passCode"', ShowRegistrationPass::SHOW_IT, 'Print</button>'], false);
        $page->assertDontSee('There is no such event.');
        $this->assertCount($query === '?event=REFUSED' ? 1 : 0, $this->api->callsTo('GET', '/api/v1/events/'.$refused));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function ended(): array
    {
        return [
            'canceled' => [['cancellation' => ['canceledAt' => A::MOMENT, 'reason' => 'The instructor is ill.']], ShowRegistrationPass::CANCELED],
            'over' => [['over' => true], ShowRegistrationPass::OVER],
        ];
    }

    /**
     * @param  array<string, mixed>  $fields  What the event answers.
     */
    #[DataProvider('ended')]
    public function test_a_class_canceled_or_over_says_the_pass_opens_nothing_and_draws_no_code_and_no_print(array $fields, string $words): void
    {
        $this->scriptEvent(['move' => ['movedAt' => A::MOMENT, 'reason' => 'The room is being painted.'], ...$fields]);

        $page = $this->get('/registrations/pass?event='.$this->eventId);

        $page->assertOk()->assertSeeInOrder(['Sample class', '2:00 pm to 4:00 pm', $words]);
        $page->assertDontSee('id="passCode"', false)->assertDontSee('Print</button>', false)->assertDontSee('/assets/pass.js', false)
            ->assertDontSee(ShowRegistrationPass::SHOW_IT)->assertDontSee(ShowRegistrationPass::MOVED);
    }

    public function test_a_moved_class_says_the_pass_works_at_the_new_times_above_them(): void
    {
        $this->scriptEvent(['move' => ['movedAt' => A::MOMENT, 'reason' => 'The room is being painted.']]);

        $this->get('/registrations/pass?event='.$this->eventId)->assertOk()
            ->assertSeeInOrder(['Sample class', ShowRegistrationPass::MOVED, '2:00 pm to 4:00 pm', 'id="passCode"', 'Print</button>'], false);
    }

    #[DataProvider('shortAnswers')]
    public function test_the_short_answer_of_a_class_for_members_says_where_it_is_held_and_that_it_moved_or_is_over(bool $over, string $words): void
    {
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $whole = C::event('event', 'Sample class', $starts, ['move' => ['movedAt' => A::MOMENT, 'reason' => 'The room is being painted.'], 'over' => $over]);
        $this->api->respond('GET', '/api/v1/events/'.$this->eventId, 200, ['etag' => '"ra600f861229215daa05893476e4330d3"', ...array_intersect_key($whole, array_flip(['id', 'etag', 'title', 'whoCanCome', 'meetings', 'place', 'over', 'move'])), 'whole' => false]);

        $page = $this->get('/registrations/pass?event='.$this->eventId)->assertOk();

        $page->assertSeeInOrder(['Sample class', '2:00 pm to 4:00 pm', 'Area one'])->assertSee($words);
        $over ? $page->assertDontSee('id="passCode"', false) : $page->assertSeeInOrder([ShowRegistrationPass::MOVED, 'id="passCode"'], false);
    }

    /**
     * @return array<string, array{0: bool, 1: string}>
     */
    public static function shortAnswers(): array
    {
        return [
            'moved' => [false, ShowRegistrationPass::MOVED],
            'over' => [true, ShowRegistrationPass::OVER],
        ];
    }

    public function test_the_page_sends_no_referrer_and_is_not_kept_as_the_previous_address(): void
    {
        $this->get('/registrations/notWorking')->assertOk()->assertHeader('Referrer-Policy', 'same-origin');
        $this->scriptEvent();

        $this->get('/registrations/pass?event='.$this->eventId)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');

        $session = $this->app->make('session.store');
        $this->assertInstanceOf(Store::class, $session);
        $this->assertStringEndsWith('/registrations/notWorking', (string) $session->previousUrl());
    }

    public function test_the_pages_script_sends_nothing_and_writes_the_pass_nowhere(): void
    {
        $script = (string) preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', (string) file_get_contents(public_path('assets/pass.js')));

        $uses = array_values(array_map('trim', preg_grep('/passText/', explode("\n", $script)) ?: []));
        $this->assertSame([
            'const passText = window.location.hash.slice(1);',
            'if (!PASS.test(passText)) {',
            "if (window.location.hash !== '#' + passText) {",
            "window.history.replaceState(window.history.state, '', '#' + passText);",
            "code.addData(passText, 'Byte');",
        ], $uses, 'The pass is read from the fragment, tested against its pattern, put back as the fragment, and given to the encoder, and used nowhere else.');
        $this->assertSame(1, preg_match_all('/\bpassText\s*=/', $script), 'The pass is never given to another name.');
        $this->assertSame(2, substr_count($script, 'location'), 'The address is touched only where the pass is read and compared.');
        $this->assertSame(2, substr_count($script, 'history'), 'The history is touched only in the one line that puts the pass back.');

        foreach (['fetch', 'XMLHttpRequest', 'sendBeacon', 'WebSocket', 'EventSource', 'console', 'localStorage', 'sessionStorage', 'indexedDB', 'cookie', 'textContent', 'innerHTML', 'innerText', 'outerHTML',
            '.src', 'open(', 'href', 'action', 'location =', 'location.assign', 'location.replace', 'pushState', 'eval', 'Function(', 'import(', 'postMessage', 'Worker', 'dataset', 'name ='] as $call) {
            $this->assertStringNotContainsString($call, $script, 'pass.js holds '.$call.'.');
        }
        $this->assertStringContainsString('window.print()', $script);
    }

    /**
     * Script readEvent's answer: a class at 2:00 pm a week from now, two hours long, in Area one.
     *
     * @param  array<string, mixed>  $fields  What the answer holds besides.
     * @param  int  $meetings  How many meetings, a week apart.
     */
    private function scriptEvent(array $fields = [], int $meetings = 1): void
    {
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->respond('GET', '/api/v1/events/'.$this->eventId, 200, C::event('event', 'Sample class', $starts, $fields, $meetings));
    }
}
