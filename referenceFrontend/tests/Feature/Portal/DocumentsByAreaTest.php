<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Documents\ShowDocuments;
use App\Services\Admin\AdminFeedback;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\PricingLevelAnswers;

/**
 * The member's Resources page, one list grouped by area (docs/design.md POR-15, CNT-2, CNT-7, EVT-11),
 * with the client faked: the organization's group first and each area by name, each item by title, documents
 * before links; a menu document the person is not in the audience of left out, whatever they may read; a holding's
 * documents under its certification's area; a registration's under its session's first area; an item reached two
 * ways drawn once; Sign it beside a document still to sign; the search past ten items; Show older, where the
 * groups grow; and three calls for the page. A document's or a link's description stands under its title.
 */
final class DocumentsByAreaTest extends PortalTestCase
{
    public function test_the_groups_stand_the_organization_first_then_each_area_by_name_each_by_title_from_three_calls(): void
    {
        $this->signInAsMember();
        $this->answerMenu([self::menuDocument('rules', 'Shop rules'), self::menuDocument('bylaws', 'Bylaws')]);
        $this->answerHoldings([self::holding('wood', 'Wood shop', [self::summary('jointer', 'Jointer checklist')]), self::holding('first', null, [self::summary('aid', 'First aid kit')])]);
        $this->answerRegistrations([
            self::registration('laser', 'Laser class', [self::area('laserRoom', 'Laser room'), self::area('wood', 'Wood shop')], [self::summary('laserHandout', 'Laser handout')], ['links' => [['title' => 'Slides', 'url' => 'https://slides.example.org/laser', 'description' => '']], 'programLinks' => [['title' => 'A video', 'url' => 'https://video.example.org/laser', 'description' => '']]]),
            self::registration('dropped', 'Dropped class', [self::area('attic', 'Attic')], [self::summary('droppedNotes', 'Dropped notes')], ['state' => 'canceled', 'canceledAt' => A::MOMENT]),
        ]);

        $html = (string) $this->get('/portal/documents')->assertOk()->getContent();

        $this->assertSame(['The whole organization', 'Laser room', 'Wood shop'], $this->headings($html), 'An area with nothing, or only a canceled class\'s, is not drawn.');
        $this->assertMatchesRegularExpression('#The whole organization.*>Bylaws</a>.*>First aid kit</a>.*>Shop rules</a>.*Laser room.*>Laser handout</a>.*>A video</a>.*>Slides</a>.*Wood shop.*>Jointer checklist</a>#s', $html);
        $this->assertStringNotContainsString('Dropped notes', $html);
        $this->assertStringNotContainsString('programCard', $html, 'No card.');
        $this->assertStringNotContainsString('data-testid="documentsSearch"', $html, 'A short list has no search.');
        $this->assertSame([['inMenu' => 'true', 'limit' => '200']], array_column($this->api->callsTo('GET', '/api/v1/documents'), 'query'));
        $this->assertSame([['limit' => '200']], array_column($this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/certificationHoldings'), 'query'));
        $this->assertSame([['sort' => '-createdAt', 'limit' => '200']], array_column($this->api->callsTo('GET', $this->registrations()), 'query'));
    }

    public function test_a_description_is_drawn_under_its_documents_or_its_links_title_and_none_draws_nothing(): void
    {
        $this->signInAsMember();
        $this->answerMenu([[...self::menuDocument('rules', 'Shop rules'), 'description' => 'What to do before you use any tool.'], self::menuDocument('bylaws', 'Bylaws')]);
        $this->answerHoldings([]);
        $this->answerRegistrations([self::registration('laser', 'Laser class', [self::area('laserRoom', 'Laser room')], [], ['links' => [['title' => 'Prusa Slicer', 'url' => 'https://slicer.example.org/', 'description' => 'The program that prepares a model for the printer.']]])]);

        $html = (string) $this->get('/portal/documents')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#>Shop rules</a>.*<span class="text-secondary small ms-2" data-testid="groupItemsDescription">What to do before you use any tool.</span>#s', $html);
        $this->assertMatchesRegularExpression('#>Prusa Slicer<.*<span class="text-secondary small ms-2" data-testid="groupItemsDescription">The program that prepares a model for the printer.</span>#s', $html);
        $this->assertSame(2, substr_count($html, 'data-testid="groupItemsDescription"'), 'Bylaws has none, and nothing is drawn for it.');
    }

    public function test_a_menu_document_the_person_is_not_in_the_audience_of_is_not_drawn_though_they_may_read_it(): void
    {
        $this->signInAsMember();
        $this->answerMenu([self::menuDocument('rules', 'Shop rules'), self::menuDocument('board', 'Board minutes', false)]);
        $this->answerHoldings([]);
        $this->answerRegistrations([]);

        $html = (string) $this->get('/portal/documents')->assertOk()->getContent();

        $this->assertStringContainsString('>Shop rules</a>', $html);
        $this->assertStringNotContainsString('Board minutes', $html, 'An admin who reads every document sees only what they are in the audience of.');
    }

    public function test_an_item_reached_two_ways_is_drawn_once_in_the_first_group_it_falls_in(): void
    {
        $this->signInAsMember();
        $this->answerMenu([self::menuDocument('rules', 'Shop rules')]);
        $this->answerHoldings([self::holding('wood', 'Wood shop', [self::summary('rules', 'Shop rules'), self::summary('dust', 'Dust collection')])]);
        $slides = ['title' => 'Slides', 'url' => 'https://slides.example.org/one', 'description' => ''];
        $this->answerRegistrations([
            self::registration('wood', 'Wood class', [self::area('wood', 'Wood shop')], [self::summary('dust', 'Dust collection')], ['links' => [$slides]]),
            self::registration('art', 'Art class', [self::area('art', 'Art room')], [], ['links' => [$slides]]),
            self::registration('online', 'Online class', [], [], ['links' => [['title' => 'Recording', 'url' => 'https://video.example.org/online', 'description' => '']]]),
        ]);

        $html = (string) $this->get('/portal/documents')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '>Shop rules</a>'));
        $this->assertSame(1, substr_count($html, '>Dust collection</a>'));
        $this->assertSame(1, substr_count($html, '>Slides</a>'), 'A link is one by its address.');
        $this->assertSame(['The whole organization', 'Art room', 'Wood shop'], $this->headings($html));
        $this->assertMatchesRegularExpression('#The whole organization.*>Shop rules</a>.*>Recording</a>.*Art room.*>Slides</a>.*Wood shop.*>Dust collection</a>#s', $html, 'A session held at no area is the organization\'s.');
    }

    public function test_sign_it_stands_beside_a_document_a_registration_names_as_still_to_sign(): void
    {
        $this->signInAsMember();
        $this->answerMenu([]);
        $this->answerHoldings([]);
        $this->answerRegistrations([self::registration('laser', 'Laser class', [], [self::summary('laserRules', 'Laser rules'), self::summary('laserHandout', 'Laser handout')], [
            'toSign' => [['documentId' => A::id('laserRules'), 'versionNumber' => 3, 'title' => 'Laser rules']],
        ])]);

        $html = (string) $this->get('/portal/documents')->assertOk()->getContent();

        $this->assertStringContainsString('href="/portal/agreements/'.A::id('laserRules').'/versions/3?session='.A::id('laserEvent').'" data-testid="groupItemsSign">Sign it', $html);
        $this->assertSame(1, substr_count($html, 'data-testid="groupItemsSign"'));
    }

    public function test_past_ten_items_the_search_narrows_every_group_and_says_when_nothing_matches(): void
    {
        $this->signInAsMember();
        $menu = [];
        for ($at = 1; $at <= 9; $at++) {
            $menu[] = self::menuDocument('menu'.$at, 'Menu document '.$at);
        }
        $this->answerMenu($menu);
        $this->answerHoldings([self::holding('wood', 'Wood shop', [self::summary('woodSlides', 'Wood slides deck')])]);
        $this->answerRegistrations([self::registration('laser', 'Laser class', [self::area('laserRoom', 'Laser room')], [self::summary('laserHandout', 'Laser handout')], ['links' => [['title' => 'Laser slides', 'url' => 'https://slides.example.org/laser', 'description' => '']]])]);

        $this->assertStringContainsString('data-testid="documentsSearch"', (string) $this->get('/portal/documents')->assertOk()->getContent());
        $html = (string) $this->get('/portal/documents?'.ShowDocuments::SEARCH_FIELD.'=SLIDES')->assertOk()->getContent();

        $this->assertSame(['Laser room', 'Wood shop'], $this->headings($html));
        $this->assertStringContainsString('>Laser slides</a>', $html);
        $this->assertStringContainsString('>Wood slides deck</a>', $html);
        $this->assertStringNotContainsString('Laser handout', $html);
        $this->assertStringNotContainsString('Menu document', $html);
        $this->assertStringContainsString('Clear search', $html);
        $this->get('/portal/documents?'.ShowDocuments::SEARCH_FIELD.'=bandsaw')->assertOk()->assertSeeText('Nothing matches “bandsaw”.');
    }

    public function test_show_older_reads_the_next_page_of_registrations_and_the_groups_grow(): void
    {
        $this->signInAsMember();
        $this->answerMenu([]);
        $this->answerHoldings([]);
        $this->api->respond('GET', $this->registrations(), 200, A::list([self::registration('laser', 'Laser class', [], [self::summary('laserHandout', 'Laser handout')])], 'olderOnes'));
        $this->api->respond('GET', $this->registrations(), 200, A::list([self::registration('laser', 'Laser class', [], [self::summary('laserHandout', 'Laser handout')])], 'olderOnes'));
        $this->api->respond('GET', $this->registrations(), 200, A::list([self::registration('lathe', 'Lathe class', [self::area('wood', 'Wood shop')], [self::summary('latheNotes', 'Lathe notes')])]));

        $html = (string) $this->get('/portal/documents')->assertOk()->getContent();

        $this->assertStringContainsString('href="/portal/documents?'.ShowDocuments::OLDER_FIELD.'=1"', $html);
        $this->assertStringContainsString('data-mh-target="'.ShowDocuments::LIST.'"', $html);
        $this->assertStringContainsString('>Show older<', $html);

        $older = (string) $this->get('/portal/documents?'.ShowDocuments::OLDER_FIELD.'=1')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#Laser handout.*Wood shop.*Lathe notes#s', $older, 'The newer page stays and the older one is added.');
        $this->assertStringNotContainsString('data-testid="showOlder"', $older);
        $this->assertSame('olderOnes', $this->api->callsTo('GET', $this->registrations())[2]['query']['cursor']);
    }

    public function test_with_nothing_it_says_so_and_a_sentence_a_write_flashed_is_said_before_the_head(): void
    {
        $this->signInAsMember();
        $this->answerMenu([]);
        $this->answerHoldings([]);
        $this->answerRegistrations([]);

        $html = (string) $this->withSession([AdminFeedback::DONE => 'Profile saved'])->get('/portal/documents')->assertOk()->getContent();

        $this->assertStringContainsString('Nothing has been shared with you yet.', $html);
        $this->assertStringContainsString('<title>Resources', $html);
        $this->assertSame(1, substr_count($html, 'data-mh-notice data-testid="done">Profile saved</div>'));
        $this->assertLessThan(strpos($html, '<h1'), strpos($html, 'Profile saved'));
    }

    /**
     * The headings of the groups, in order.
     *
     * @param  string  $html  The page.
     * @return list<string>
     */
    private function headings(string $html): array
    {
        preg_match_all('#class="card-title" id="documentsGroup\d+">([^<]*)</h2>#', $html, $found);

        return array_map(static fn (string $heading): string => html_entity_decode($heading), $found[1]);
    }

    /**
     * Script the documents of the menu.
     *
     * @param  list<array<string, mixed>>  $items  The documents.
     */
    private function answerMenu(array $items): void
    {
        $this->api->respond('GET', '/api/v1/documents', 200, A::list($items));
    }

    /**
     * Script the person's holdings.
     *
     * @param  list<array<string, mixed>>  $items  The holdings.
     */
    private function answerHoldings(array $items): void
    {
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/certificationHoldings', 200, A::list($items));
    }

    /**
     * Script the person's registrations, one page.
     *
     * @param  list<array<string, mixed>>  $rows  The rows.
     */
    private function answerRegistrations(array $rows): void
    {
        $this->api->respond('GET', $this->registrations(), 200, A::list($rows));
    }

    /**
     * The path of the person's registrations.
     */
    private function registrations(): string
    {
        return '/api/v1/people/'.$this->personId.'/registrations';
    }

    /**
     * A document of the menu, as the list answers it.
     *
     * @param  string  $word  What makes its id.
     * @param  string  $title  Its title.
     * @param  bool  $inAudience  Whether the person is in its audience.
     * @return array<string, mixed>
     */
    private static function menuDocument(string $word, string $title, bool $inAudience = true): array
    {
        return ['id' => A::id($word), 'etag' => '"r'.md5($word.($inAudience ? 'in' : 'out')).'"', 'title' => $title, 'description' => '', 'audience' => null, 'inMenu' => true, 'signing' => null, 'version' => 1,
            'bodyFormat' => 'markdown', 'changedAt' => A::MOMENT, 'retiredAt' => null, 'linkUrl' => null, 'yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => $inAudience]];
    }

    /**
     * A document as another record carries it.
     *
     * @param  string  $word  What makes its id.
     * @param  string  $title  Its title.
     * @return array<string, mixed>
     */
    private static function summary(string $word, string $title): array
    {
        return ['id' => A::id($word), 'etag' => '"r'.md5($word).'"', 'title' => $title, 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => false, 'linkUrl' => null];
    }

    /**
     * An area, by its id and name.
     *
     * @param  string  $word  What makes its id.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function area(string $word, string $name): array
    {
        return ['id' => A::id($word), 'etag' => '"r'.md5('area'.$word).'"', 'name' => $name];
    }

    /**
     * A holding of the person's, as their list answers it to them.
     *
     * @param  string  $word  What makes its ids.
     * @param  ?string  $area  The name of its certification's area; null for the organization's.
     * @param  list<array<string, mixed>>  $documents  The documents its certification carries.
     * @return array<string, mixed>
     */
    private static function holding(string $word, ?string $area, array $documents): array
    {
        return [
            'id' => A::id($word.'Holding'), 'etag' => '"r'.md5($word.'holding').'"', 'person' => A::personSummary('member', 'Sample Member'),
            'certification' => ['id' => A::id($word.'Certification'), 'etag' => '"r'.md5($word.'certification').'"', 'name' => ucfirst($word).' certification'],
            'state' => 'current', 'validFrom' => '2000-01-01', 'validUntil' => null, 'renewableFrom' => null, 'renewableUntil' => null,
            'documents' => $documents, 'area' => $area === null ? null : self::area(lcfirst(strtr($area, [' ' => ''])), $area),
            'lastGrant' => ['id' => A::id($word.'Grant'), 'etag' => '"r'.md5($word.'grant').'"', 'method' => 'hand', 'grantedBy' => null, 'note' => null, 'grantedAt' => A::MOMENT, 'periodStartsOn' => '2000-01-01', 'sourceSession' => null, 'unmetRequirements' => null],
            'refresher' => null, 'revocation' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, 'lastUsedAt' => null, 'carries' => [], 'carriedPermissions' => [], 'neededBy' => [],
        ];
    }

    /**
     * A registration of the person's, as their list answers it to them.
     *
     * @param  string  $word  What makes its ids.
     * @param  string  $title  The session's title.
     * @param  list<array<string, mixed>>  $areas  The areas its session is held in.
     * @param  list<array<string, mixed>>  $documents  Its program's documents.
     * @param  array<string, mixed>  $fields  The fields that differ.
     * @return array<string, mixed>
     */
    private static function registration(string $word, string $title, array $areas, array $documents, array $fields = []): array
    {
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-2 days')->format('Y-m-d\TH:i:s\Z');

        return [
            'id' => A::id($word),
            'etag' => '"r'.md5($word.json_encode($fields)).'"', 'session' => ['id' => A::id($word.'Event'), 'etag' => '"rbbb530eb36634cc64056c3424681e7ef"', 'name' => $title],
            'person' => A::personSummary('member', 'Sample Member'), 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => ['amount' => 0, 'currency' => 'USD'], 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => false,
            'sessionStartsAt' => $starts, 'mayCancelUntil' => $starts, 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [],
            'noShow' => null, 'sessionReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
            'program' => ['id' => A::id($word.'Program'), 'etag' => '"r'.md5($word.'program').'"', 'name' => $title.' program'],
            'documents' => $documents, 'toSign' => [], 'links' => [], 'programLinks' => [], 'areas' => $areas,
            ...$fields,
        ];
    }
}
