<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use App\ApiClient\Program;
use App\ApiClient\Session;
use App\Support\Addresses\Addresses;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\ProgramAnswers;

/**
 * Addresses with words (docs/design.md POR-24), with the client faked: a program's address is its id and the
 * words of its name, a session's its id and the words of its program's name and its day; an address with
 * words that differ, or none, is answered with a permanent redirect to the right one, the query kept; a
 * program's one address draws the visitor's page and the member's; a press made on the page comes back to
 * it; a public page carries its canonical address and a sentence, any other page `noindex`; and a session
 * anyone may come to carries its Event markup.
 */
final class AddressesTest extends PortalTestCase
{
    /** The day the sample session starts on. */
    private const string DAY = '2030-01-15';

    public function test_a_programs_address_is_its_id_and_the_words_of_its_name_and_a_sessions_adds_its_day(): void
    {
        $addresses = $this->app->make(Addresses::class);
        $program = Program::fromArray(ProgramAnswers::program('lathe', ['name' => 'Wood Lathe: Basics']));
        $session = Session::fromArray(self::sampleSession([]));

        $this->assertSame('http://localhost/programs/'.A::id('lathe').'/wood-lathe-basics', $addresses->program($program));
        $this->assertSame('/sessions/'.A::id('event').'/sample-program-'.self::DAY, $addresses->session($session, false));
    }

    public function test_an_address_with_no_words_or_the_wrong_ones_is_redirected_for_good_to_the_right_one_with_its_query(): void
    {
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('lathe'), 200, ProgramAnswers::program('lathe', ['name' => 'Wood lathe']));
        $this->api->fallback('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id('event'), 200, self::sampleSession([]));
        $program = 'http://localhost/programs/'.A::id('lathe').'/wood-lathe';
        $session = 'http://localhost/sessions/'.A::id('event').'/sample-program-'.self::DAY;

        $this->get('/programs/'.A::id('lathe'))->assertStatus(308)->assertRedirect($program);
        $this->get('/programs/'.A::id('lathe').'/old-name?ref=list')->assertStatus(308)->assertRedirect($program.'?ref=list');
        $this->get('/sessions/'.A::id('event').'?view=month')->assertStatus(308)->assertRedirect($session.'?view=month');
        $this->get('/sessions/'.A::id('event').'/sample-program-2030-01-14')->assertStatus(308)->assertRedirect($session);
        $this->get($program)->assertOk();
        $this->get($session)->assertOk();
    }

    public function test_a_programs_one_address_draws_the_visitors_page_and_the_members_page(): void
    {
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('lathe'), 200, ProgramAnswers::program('lathe', ['name' => 'Wood lathe']));
        $this->api->fallback('GET', '/api/v1/sessions', 200, A::list([]));
        $address = '/programs/'.A::id('lathe').'/wood-lathe';

        $visitor = $this->get($address)->assertOk();
        $this->signInAsMember();
        $member = $this->get($address)->assertOk();

        $visitor->assertSee('data-testid="publicProgramPage"', false)->assertDontSee('data-testid="portalNavigation"', false);
        $member->assertSee('data-testid="publicProgramPage"', false)->assertSee('data-testid="portalNavigation"', false);
        $this->get('/portal/classes/'.A::id('lathe'))->assertNotFound();
    }

    public function test_a_press_made_on_a_sessions_page_comes_back_to_that_page(): void
    {
        $this->signInAsMember();
        $page = 'http://localhost/sessions/'.A::id('event').'/sample-program-'.self::DAY;

        $this->call('DELETE', '/sessions/'.A::id('event').'/discount-code', [], [], [], InPlace::pressed('eventYours', $page))
            ->assertNoContent()->assertHeader('MH-Go', $page);
    }

    public function test_a_public_page_carries_its_canonical_address_and_a_sentence_and_any_other_page_noindex(): void
    {
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('lathe'), 200, ProgramAnswers::program('lathe', ['name' => 'Wood lathe', 'descriptionText' => "Turning between centers. Bring glasses.\nWear boots."]));
        $this->api->fallback('GET', '/api/v1/sessions', 200, A::list([]));

        $head = self::headOf((string) $this->get('/programs/'.A::id('lathe').'/wood-lathe')->assertOk()->getContent());
        $signIn = self::headOf((string) $this->get('/walk-in')->assertOk()->getContent());

        $this->assertStringContainsString('<link rel="canonical" href="http://localhost/programs/'.A::id('lathe').'/wood-lathe">', $head);
        $this->assertStringContainsString('<meta name="description" content="Turning between centers.">', $head);
        $this->assertStringContainsString('<meta property="og:url" content="http://localhost/programs/'.A::id('lathe').'/wood-lathe">', $head);
        $this->assertStringNotContainsString('noindex', $head);
        $this->assertStringContainsString('<meta name="robots" content="noindex">', $signIn);
        $this->assertStringNotContainsString('rel="canonical"', $signIn);
    }

    public function test_a_session_anyone_may_come_to_carries_its_event_markup_as_one_json_block_and_nothing_else_inline(): void
    {
        $this->api->respond('GET', '/api/v1/organization', 200, ['etag' => '"r4d9a4d14aac852e304bbee7801e7dcbe"', ...A::organization(), 'postalAddress' => ['1 Sample Street', 'Sample City, FL 33601']]);
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id('event'), 200, self::sampleSession([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id('members'), 200, self::sampleSession(['id' => A::id('members'), 'etag' => '"r08e6ee8ab1e9b1b70aa60ec26dfd9674"', 'audience' => 'members']));
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([]));

        $html = (string) $this->get('/sessions/'.A::id('event').'/sample-program-'.self::DAY)->assertOk()->getContent();
        $members = (string) $this->get('/sessions/'.A::id('members').'/sample-program-'.self::DAY)->assertOk()->getContent();

        $this->assertSame(1, preg_match_all('#<script type="application/ld\+json" data-testid="eventMarkup">(.*?)</script>#s', $html, $blocks));
        $markup = json_decode($blocks[1][0], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['Event', 'Sample class', 'http://localhost/sessions/'.A::id('event').'/sample-program-'.self::DAY], [$markup['@type'], $markup['name'], $markup['offers']['url']]);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\s(?:src=|type="application\/ld\+json"))[^>]*>/i', $html, 'The JSON block is data no browser runs; nothing else is inline.');
        $this->assertStringContainsString('<meta property="og:url" content="http://localhost/sessions/'.A::id('event').'/sample-program-'.self::DAY.'">', $html);
        $this->assertStringNotContainsString('application/ld+json', $members, 'A session for members has none.');
    }

    /**
     * The sample session, as readSession answers a visitor, with fields in place of its own.
     *
     * @param  array<string, mixed>  $fields  The fields.
     * @return array<string, mixed>
     */
    private static function sampleSession(array $fields): array
    {
        return C::session('event', 'Sample class', new \DateTimeImmutable(self::DAY.'T18:00:00Z'), $fields);
    }

    /**
     * A page's head.
     *
     * @param  string  $html  The page.
     */
    private static function headOf(string $html): string
    {
        return (string) strstr($html, '</head>', true);
    }
}
