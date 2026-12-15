<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Documents\ShowDocuments;
use App\Services\Admin\AdminFeedback;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\PricingLevelAnswers;

/**
 * The member's Documents page in parts (docs/design.md POR-15, CNT-7, EVT-11), with the client faked: a person
 * with a few documents sees them and nothing else, no search and no card; a person who took many classes sees
 * a card for each program, newest class first, five open, each document once with Sign it beside one still to
 * sign, and each class's links under "From your class, {day}"; a session's links in a part of their
 * own; the search by title with script off, and its empty result; the classes' pager where the registrations
 * go on; nothing the server did not answer; and two calls for the page, whatever its rows.
 */
final class DocumentsForYouTest extends PortalTestCase
{
    public function test_a_person_with_three_documents_sees_them_with_no_search_and_no_card_from_two_calls(): void
    {
        $this->signInAsMember();
        $this->answerDocuments(3);
        $this->answerRegistrations([]);

        $html = (string) $this->get('/portal/documents')->assertOk()->getContent();

        $this->assertSame(3, substr_count($html, 'data-testid="pageLine"'));
        $this->assertStringNotContainsString('data-testid="documentsSearch"', $html, 'A short list has no search.');
        $this->assertStringNotContainsString('data-testid="programCard"', $html);
        $this->assertStringNotContainsString('data-testid="eventLinks"', $html);
        $this->assertStringNotContainsString('rel="next"', $html);
        $this->assertSame([['inMenu' => 'true', 'limit' => '50', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/documents'), 'query'));
        $this->assertSame([['sort' => '-createdAt', 'limit' => '200', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', $this->registrations()), 'query'));
    }

    public function test_a_sentence_a_write_flashed_is_said_before_the_pages_head_though_the_page_draws_none_of_its_own(): void
    {
        $this->signInAsMember();
        $this->answerDocuments(3);
        $this->answerRegistrations([]);

        $html = (string) $this->withSession([AdminFeedback::DONE => 'Profile saved'])->get('/portal/documents')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-mh-notice data-testid="done">Profile saved</div>'));
        $this->assertLessThan(strpos($html, '<h1'), strpos($html, 'Profile saved'));
    }

    public function test_a_person_who_took_many_classes_sees_a_card_for_each_program_newest_first_five_open_each_document_once(): void
    {
        $this->signInAsMember();
        $this->answerDocuments(2);
        $rows = [];
        foreach (['Lathe', 'Bandsaw', 'Router', 'Welding', 'Soldering', 'Sewing'] as $at => $program) {
            $rows[] = self::registration(strtolower($program), $program.' class', '-'.(10 + $at).' days', $program.' basics', [self::document(strtolower($program).'Notes', $program.' notes')]);
        }
        $handout = self::document('laserHandout', 'Laser handout');
        $placeAgreement = self::document('laserRules', 'Laser rules', true);
        $rows[] = self::registration('laserFirst', 'Laser class', '-40 days', 'Laser basics', [$handout, $placeAgreement], ['links' => [['title' => 'First slides', 'url' => 'https://slides.example.org/first']]]);
        $rows[] = self::registration('laserAgain', 'Laser class', '-2 days', 'Laser basics', [$handout, $placeAgreement], [
            'links' => [['title' => 'Second slides', 'url' => 'https://slides.example.org/second']],
            'toSign' => [['documentId' => A::id('laserRules'), 'versionNumber' => 3, 'title' => 'Laser rules']],
        ]);
        $rows[] = self::registration('dropped', 'Dropped class', '-1 days', 'Dropped program', [self::document('droppedNotes', 'Dropped notes')], ['state' => 'canceled', 'canceledAt' => A::MOMENT]);
        $rows[] = self::registration('bare', 'Bare class', '-3 days', 'Bare program', []);
        $this->answerRegistrations($rows);

        $html = (string) $this->get('/portal/documents')->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="documentsSearch"', $html, 'A long list offers its search.');
        $this->assertSame(7, substr_count($html, 'data-testid="programCard"'), 'A program taken twice is one card, and a program that gave nothing, or a canceled class, none.');
        $this->assertSame(5, preg_match_all('#data-testid="programCard"\s+open#', $html), 'The first five are open.');
        $this->assertMatchesRegularExpression('#Laser basics.*Lathe basics.*Bandsaw basics.*Router basics.*Welding basics.*Soldering basics.*Sewing basics#s', $html);
        $this->assertStringNotContainsString('Dropped notes', $html);
        $this->assertStringNotContainsString('Bare program', $html);
        $this->assertSame(1, substr_count($html, '>Laser handout</a>'), 'A document is listed once however many classes of its program the person took.');
        $this->assertStringContainsString('href="/portal/agreements/'.A::id('laserRules').'/versions/3?session='.A::id('laserAgainEvent').'" data-testid="programDocumentsSign">Sign it', $html, 'A document still to sign leads to its signing.');
        $this->assertMatchesRegularExpression('#Laser handout.*Laser rules.*Sign it.*From your class, '.self::shownDay('-2 days').'.*Second slides.*From your class, '.self::shownDay('-40 days').'.*First slides#s', $html);
        $this->assertStringContainsString('<a href="https://slides.example.org/second" target="_blank" rel="noopener noreferrer" data-testid="classLinksClassLink">Second slides</a>', $html);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/documents'));
        $this->assertCount(1, $this->api->callsTo('GET', $this->registrations()), 'One call for every program and class.');
    }

    public function test_a_programs_own_links_stand_once_under_its_card_after_its_documents_and_before_each_classs_links(): void
    {
        $this->signInAsMember();
        $this->answerDocuments(0);
        $programLinks = [['title' => 'Safety video', 'url' => 'https://video.example.org/safety']];
        $this->answerRegistrations([
            self::registration('laserFirst', 'Laser class', '-40 days', 'Laser basics', [self::document('laserHandout', 'Laser handout')], ['programLinks' => $programLinks, 'links' => [['title' => 'First slides', 'url' => 'https://slides.example.org/first']]]),
            self::registration('laserAgain', 'Laser class', '-2 days', 'Laser basics', [self::document('laserHandout', 'Laser handout')], ['programLinks' => $programLinks, 'links' => []]),
        ]);

        $html = (string) $this->get('/portal/documents')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-testid="programCard"'));
        $this->assertSame(1, substr_count($html, '>Safety video</a>'), 'The program\'s link is listed once however many classes of it the person took.');
        $this->assertMatchesRegularExpression('#Laser handout.*Safety video.*From your class, '.self::shownDay('-40 days').'.*First slides#s', $html, 'After the documents, before the classes\' links.');
        $this->assertStringContainsString('<a href="https://video.example.org/safety" target="_blank" rel="noopener noreferrer" data-testid="programDocumentsProgramLink">Safety video</a>', $html);
    }

    public function test_a_general_events_links_stand_in_a_part_of_their_own_by_its_name_and_day(): void
    {
        $this->signInAsMember();
        $this->answerDocuments(1);
        $this->answerRegistrations([self::registration('openNight', 'Open night', '-4 days', null, null, ['links' => [['title' => 'Night photos', 'url' => 'https://photos.example.org/night']]])]);

        $html = (string) $this->get('/portal/documents')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#From your sessions.*Open night, '.self::shownDay('-4 days').'.*Night photos#s', $html);
        $this->assertStringNotContainsString('data-testid="programCard"', $html);
    }

    public function test_nothing_is_drawn_that_the_server_did_not_answer_for_the_person(): void
    {
        $this->signInAsMember();
        $this->answerDocuments(0);
        $this->answerRegistrations([self::registration('quiet', 'Quiet class', '-4 days', 'Quiet program', [self::document('quietNotes', 'Quiet notes')], ['links' => null])]);

        $html = (string) $this->get('/portal/documents')->assertOk()->getContent();

        $this->assertStringContainsString('Quiet notes', $html);
        $this->assertStringNotContainsString('From your class', $html, 'Links the server gave none of are not drawn.');
        $this->assertStringNotContainsString('Sign it', $html, 'Nothing is said to be still to sign that the server did not name.');
        $this->assertStringNotContainsString('data-testid="pages"', $html, 'The menu\'s part is not drawn when it has no rows and the programs do.');
    }

    public function test_the_search_narrows_every_part_by_title_with_script_off_and_says_when_nothing_matches(): void
    {
        $this->signInAsMember();
        $this->answerDocuments(9);
        $this->answerRegistrations([
            self::registration('laser', 'Laser class', '-2 days', 'Laser basics', [self::document('laserHandout', 'Laser handout'), self::document('laserNotes', 'Cutting notes')], ['links' => [['title' => 'Laser slides', 'url' => 'https://slides.example.org/laser']]]),
            self::registration('lathe', 'Lathe class', '-5 days', 'Lathe basics', [self::document('latheNotes', 'Lathe notes')]),
        ]);

        $html = (string) $this->get('/portal/documents?'.ShowDocuments::SEARCH_FIELD.'=SLIDES')->assertOk()->getContent();

        $this->assertStringContainsString('value="SLIDES"', $html);
        $this->assertMatchesRegularExpression('#Laser basics.*From your class.*Laser slides#s', $html);
        $this->assertStringNotContainsString('Laser handout', $html);
        $this->assertStringNotContainsString('Lathe', $html);
        $this->assertStringNotContainsString('data-testid="pageLine"', $html, 'No document of the menu has the term.');
        $this->assertStringContainsString('Clear search', $html);

        $this->get('/portal/documents?'.ShowDocuments::SEARCH_FIELD.'=bandsaw')->assertOk()->assertSeeText('Nothing matches “bandsaw”.');
    }

    public function test_show_older_classes_is_drawn_where_the_registrations_go_on_and_reads_their_next_page(): void
    {
        $this->signInAsMember();
        $this->answerDocuments(1);
        $this->answerRegistrations([self::registration('laser', 'Laser class', '-2 days', 'Laser basics', [self::document('laserHandout', 'Laser handout')])], 'olderOnes');
        $this->answerRegistrations([self::registration('lathe', 'Lathe class', '-90 days', 'Lathe basics', [self::document('latheNotes', 'Lathe notes')])]);

        $html = (string) $this->get('/portal/documents')->assertOk()->getContent();

        $this->assertStringContainsString('href="'.e(url('/portal/documents?'.ShowDocuments::CLASSES_FIELD.'=olderOnes')).'" rel="next" data-testid="nextPage" data-mh-target="'.ShowDocuments::LIST.'">Next page</a>', $html);

        $older = (string) $this->get('/portal/documents?'.ShowDocuments::CLASSES_FIELD.'=olderOnes')->assertOk()->getContent();

        $this->assertStringContainsString('Lathe notes', $older);
        $this->assertStringNotContainsString('rel="next"', $older);
        $this->assertSame('olderOnes', $this->api->callsTo('GET', $this->registrations())[1]['query']['cursor']);
    }

    /**
     * Script the documents of the menu: as many as asked.
     *
     * @param  int  $count  How many.
     */
    private function answerDocuments(int $count): void
    {
        $items = [];
        for ($at = 1; $at <= $count; $at++) {
            $items[] = ['id' => A::id('menu'.$at), 'etag' => '"r'.md5('menu'.$at).'"', 'title' => 'Menu document '.$at, 'audience' => null, 'inMenu' => true, 'signing' => null, 'version' => 1,
                'bodyFormat' => 'markdown', 'changedAt' => A::MOMENT, 'retiredAt' => null, 'linkUrl' => null, 'yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false]];
        }
        $this->api->respond('GET', '/api/v1/documents', 200, A::list($items));
    }

    /**
     * Script the person's registrations.
     *
     * @param  list<array<string, mixed>>  $rows  The rows.
     * @param  ?string  $nextCursor  The next page's cursor; null for the last.
     */
    private function answerRegistrations(array $rows, ?string $nextCursor = null): void
    {
        $this->api->respond('GET', $this->registrations(), 200, A::list($rows, $nextCursor));
    }

    /**
     * The path of the person's registrations.
     */
    private function registrations(): string
    {
        return '/api/v1/people/'.$this->personId.'/registrations';
    }

    /**
     * A document as a registration carries it.
     *
     * @param  string  $word  What makes its id.
     * @param  string  $title  Its title.
     * @param  bool  $mustBeSigned  Whether it must be signed.
     * @return array<string, mixed>
     */
    private static function document(string $word, string $title, bool $mustBeSigned = false): array
    {
        return ['id' => A::id($word), 'etag' => '"r'.md5($word).'"', 'title' => $title, 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => $mustBeSigned, 'linkUrl' => null];
    }

    /**
     * A registration of the person's, as their list answers it to them.
     *
     * @param  string  $word  What makes its ids.
     * @param  string  $title  The session's title.
     * @param  string  $starts  When its class starts, from now.
     * @param  ?string  $program  The program's name; null for a session.
     * @param  ?list<array<string, mixed>>  $documents  The program's documents; null for a session.
     * @param  array<string, mixed>  $fields  The fields that differ.
     * @return array<string, mixed>
     */
    private static function registration(string $word, string $title, string $starts, ?string $program, ?array $documents, array $fields = []): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r'.md5($word.json_encode($fields)).'"', 'session' => ['id' => A::id($word.'Event'), 'etag' => '"rbbb530eb36634cc64056c3424681e7ef"', 'name' => $title],
            'person' => A::personSummary('member', 'Sample Member'), 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => ['amount' => 0, 'currency' => 'USD'], 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => false,
            'sessionStartsAt' => self::at($starts), 'mayCancelUntil' => self::at($starts), 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [],
            'noShow' => null, 'sessionReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
            'program' => $program === null ? null : ['id' => A::id(strtolower(strtr($program, [' ' => '']))), 'etag' => '"r'.md5($program).'"', 'name' => $program],
            'documents' => $documents, 'toSign' => [], 'links' => [],
            ...$fields,
        ];
    }

    /**
     * A moment from now, as the contract writes it.
     *
     * @param  string  $relative  How far from now.
     */
    private static function at(string $relative): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify($relative)->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * The day a moment from now is shown as.
     *
     * @param  string  $relative  How far from now.
     */
    private static function shownDay(string $relative): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify($relative)->format('j M Y');
    }
}
