<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Courses\CourseDirectorySyncCard;
use App\Http\Controllers\Admin\DirectorySyncs\RemoveDirectorySync;
use App\Http\Middleware\AnswerModal;
use App\Support\Admin\IdempotencyKeys;
use Tests\Feature\Admin\Events\EventsScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * A course's Channel card (docs/design.md SLK-4, SLK-12), with the client faked: the directory syncs of
 * the people who completed the course, read with the set and the course, each with Last synced and
 * Status, and Delete redrawing the card; with none, Add a channel, which opens the Channels form with
 * People fixed to the course, sends the set and the course, and redraws the card; a fixed set the form
 * does not offer refused; the card for a person who may not see channels, and its presses drawn disabled
 * for one who may not manage them.
 */
final class CourseDirectorySyncScreensTest extends AdminScreenTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    /** A key a form sent. */
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** Where the directory syncs are. */
    private const string CHANNELS = '/api/v1/directorySyncs';

    /** What a person who manages a course's channel holds. */
    private const array MANAGES = ['events.course.view', 'messages.directorySync.view', 'messages.directorySync.manage', 'messages.list.view', 'events.course.list'];

    public function test_the_card_lists_each_channel_of_the_course_with_its_sync_and_status_read_with_the_set_and_the_course(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->scriptCourse([
            self::channel('laser', 'laser-cutting', private: true, syncedAt: A::MOMENT),
            self::channel('stuck', 'laser-old', problem: 'The chat service did not allow people to be added. Check the app.'),
        ]);

        $page = $this->get($this->page());

        self::assertAdminPage($page);
        $card = InPlace::part((string) $page->getContent(), CourseDirectorySyncCard::PART);
        $this->assertStringContainsString('Everyone who completes a class of this course is added. Nobody is removed.', $card);
        $this->assertMatchesRegularExpression('#laser-cutting.*Private.*<time datetime="2030-01-15T09:30:00Z">.*OK.*Delete#s', $card);
        $this->assertMatchesRegularExpression('#laser-old.*Not yet.*The chat service did not allow people to be added\. Check the app\.#s', $card);
        $this->assertStringNotContainsString('data-testid="addCourseChannel"', $card);
        $call = $this->api->callsTo('GET', self::CHANNELS)[0];
        $this->assertSame('completedCourse', $call['query']['set']);
        $this->assertSame(A::id('course'), $call['query']['recordId']);
    }

    public function test_a_course_with_no_channel_says_so_and_offers_add_a_channel_with_people_fixed(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->scriptCourse([]);

        $card = InPlace::part((string) $this->get($this->page())->assertOk()->getContent(), CourseDirectorySyncCard::PART);

        $this->assertStringContainsString('No channel.', $card);
        $this->assertStringContainsString('href="http://localhost/admin/directorySyncs/new?set=completedCourse&amp;courseId='.A::id('course').'" data-mh-modal="" data-mh-target="courseChannel"', $card);
    }

    public function test_add_opens_the_form_with_people_fixed_to_the_course(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->scriptForm();

        $form = $this->get('/admin/directorySyncs/new?set=completedCourse&courseId='.A::id('course'));

        self::assertAdminPage($form);
        $form->assertSee('People: Completed Laser cutting')->assertSee('name="fixed" value="1"', false);
        $form->assertSee('<input type="hidden" name="set" value="completedCourse">', false);
        $form->assertSee('<input type="hidden" name="courseId" value="'.A::id('course').'">', false);
        $form->assertDontSee('data-testid="channelSets"', false)->assertDontSee('<select class="form-select" id="directorySync-courseId"', false);
    }

    public function test_a_fixed_set_the_form_does_not_offer_is_refused_as_the_form_refuses_one(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->scriptForm();

        $unknown = (string) $this->get('/admin/directorySyncs/new?set=everyoneEver&courseId='.A::id('course'))->assertOk()->getContent();
        $otherCourse = (string) $this->get('/admin/directorySyncs/new?set=completedCourse&courseId='.A::id('elsewhere'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="channelFixedRefused".*Choose who is in the channel\.#s', $unknown);
        $this->assertMatchesRegularExpression('#data-testid="channelFixedRefused".*Choose the course\.#s', $otherCourse);
        $this->assertStringNotContainsString('name="fixed"', $unknown.$otherCourse);
    }

    public function test_the_fixed_add_sends_the_set_and_the_course_and_redraws_the_card_in_place_or_goes_back_to_the_course(): void
    {
        $this->signInHolding(self::MANAGES);
        $page = url($this->page());
        $this->api->fallback('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->answer('POST', self::CHANNELS, 201, self::channel('laser', 'laser-cutting'));
        $this->scriptCourse([self::channel('laser', 'laser-cutting')]);
        $this->api->answer('POST', self::CHANNELS, 201, self::channel('laser', 'laser-cutting'));
        $fields = ['channel' => 'existing', 'place' => A::id('chatPlugin').':C0LASER', 'fixed' => '1', 'set' => 'completedCourse', 'courseId' => A::id('course'), IdempotencyKeys::FIELD => self::KEY];

        $this->call('POST', '/admin/directorySyncs', $fields, [], [], InPlace::fromModal($page))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(CourseDirectorySyncCard::PART))->assertOk()->getContent();
        $plain = $this->from($page)->post('/admin/directorySyncs', $fields);

        $sent = $this->api->callsTo('POST', self::CHANNELS);
        $this->assertSame(['pluginId' => A::id('chatPlugin'), 'peopleSet' => ['set' => 'completedCourse', 'recordId' => A::id('course')], 'place' => 'C0LASER'], $sent[0]['body']);
        $this->assertSame(self::KEY, $sent[0]['headers']['Idempotency-Key']);
        $this->assertStringContainsString('laser-cutting', InPlace::part($html, CourseDirectorySyncCard::PART));
        $this->assertStringContainsString('data-testid="done">The channel is synced now.</div>', $html);
        $plain->assertRedirect($page);
    }

    public function test_a_refused_fixed_add_opens_the_form_fixed_again(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->fallback('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->answer('POST', self::CHANNELS, 409, A::refusal('channelAlreadySynced', 'That channel is synced already.'));

        $this->from(url($this->page()))->post('/admin/directorySyncs', ['channel' => 'existing', 'place' => A::id('chatPlugin').':C0LASER', 'fixed' => '1', 'set' => 'completedCourse', 'courseId' => A::id('course'), IdempotencyKeys::FIELD => self::KEY], [AnswerModal::HEADER => '1'])
            ->assertRedirect('/admin/directorySyncs/new?set=completedCourse&courseId='.A::id('course'));
    }

    public function test_delete_redraws_the_card_in_place(): void
    {
        $this->signInHolding(self::MANAGES);
        $page = url($this->page());
        $this->scriptCourse([self::channel('laser', 'laser-cutting')]);
        $this->api->answer('DELETE', self::CHANNELS.'/'.A::id('laser'), 204);
        $this->scriptCourse([]);

        $card = InPlace::part((string) $this->get($page)->assertOk()->getContent(), CourseDirectorySyncCard::PART);
        $this->call('DELETE', '/admin/directorySyncs/'.A::id('laser'), ['etag' => self::TAG, 'courseId' => A::id('course')], [], [], InPlace::pressed(CourseDirectorySyncCard::PART, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(CourseDirectorySyncCard::PART))->assertOk()->getContent();

        $this->assertStringContainsString('Delete this directory sync?', $card);
        $this->assertStringContainsString('data-mh-target="courseChannel"', $card);
        $this->assertStringContainsString('<input type="hidden" name="courseId" value="'.A::id('course').'">', $card);
        $this->assertStringContainsString('No channel.', InPlace::part($html, CourseDirectorySyncCard::PART));
        $this->assertStringContainsString('data-testid="done">The channel is no longer synced.</div>', $html);
    }

    public function test_each_rows_delete_sends_its_own_tag_and_after_a_change_since_only_the_refused_row_keeps_the_tag_it_sent(): void
    {
        $this->signInHolding(self::MANAGES);
        $page = url($this->page());
        $drawn = '"r00000000000000000000000000000001"';
        $other = '"r00000000000000000000000000000002"';
        $this->scriptCourse([['etag' => $drawn] + self::channel('laser', 'laser-cutting'), ['etag' => $other] + self::channel('wood', 'woodshop')]);
        $this->api->answer('DELETE', self::CHANNELS.'/'.A::id('laser'), 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->scriptCourse([['etag' => '"r0000000000000000000000000000beef"'] + self::channel('laser', 'laser-cutting'), ['etag' => $other] + self::channel('wood', 'woodshop')]);
        $rowTag = static fn (string $html, string $word): string => preg_match('#action="[^"]*/admin/directorySyncs/'.A::id($word).'".*?name="etag" value="([^"]*)"#s', $html, $found) === 1 ? html_entity_decode($found[1]) : '';

        $first = InPlace::part((string) $this->get($page)->assertOk()->getContent(), CourseDirectorySyncCard::PART);
        $this->call('DELETE', '/admin/directorySyncs/'.A::id('laser'), ['etag' => $rowTag($first, 'laser'), RemoveDirectorySync::DIRECTORY_SYNC => A::id('laser'), 'courseId' => A::id('course')], [], [], InPlace::pressed(CourseDirectorySyncCard::PART, $page))
            ->assertRedirect($page);
        $card = InPlace::part((string) $this->get($page, InPlace::read(CourseDirectorySyncCard::PART))->assertOk()->getContent(), CourseDirectorySyncCard::PART);

        $this->assertSame([$drawn, $other], [$rowTag($first, 'laser'), $rowTag($first, 'wood')]);
        $this->assertSame($drawn, $this->api->callsTo('DELETE', self::CHANNELS.'/'.A::id('laser'))[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('Someone changed this since you opened it. Open it again and make your change there.', $card);
        $this->assertSame([$drawn, $other], [$rowTag($card, 'laser'), $rowTag($card, 'wood')], 'The refused row keeps the tag it sent; the other carries its own.');
    }

    public function test_the_card_says_who_may_not_see_channels_cannot_and_reads_none(): void
    {
        $this->signInHolding(['events.course.view']);
        $this->scriptCourse(null);

        $card = InPlace::part((string) $this->get($this->page())->assertOk()->getContent(), CourseDirectorySyncCard::PART);

        $this->assertStringContainsString("You can't see channels.", $card);
        $this->assertSame([], $this->api->callsTo('GET', self::CHANNELS));
    }

    public function test_add_and_delete_are_drawn_disabled_for_who_may_see_but_not_manage_channels(): void
    {
        $this->signInHolding(['events.course.view', 'messages.directorySync.view']);
        $this->scriptCourse([]);
        $this->signInHolding(['events.course.view', 'messages.directorySync.view']);
        $this->scriptCourse([self::channel('laser', 'laser-cutting')]);

        $empty = $this->get($this->page());
        $listed = $this->get($this->page());

        self::assertControlDisabled($empty, 'addCourseChannel');
        self::assertControlDisabled($listed, 'deleteCourseChannel');
    }

    /**
     * The course's page.
     */
    private function page(): string
    {
        return '/admin/courses/'.A::id('course');
    }

    /**
     * Script the reads of one drawing of the course's page.
     *
     * @param  ?list<array<string, mixed>>  $channels  The channels listDirectorySyncs answers; null where the page reads none.
     */
    private function scriptCourse(?array $channels): void
    {
        $this->api->answer('GET', '/api/v1/courses/'.A::id('course'), 200, self::course());
        $this->api->answer('GET', '/api/v1/courses/'.A::id('course').'/instructors', 200, A::list([]));
        if ($channels !== null) {
            $this->api->answer('GET', self::CHANNELS, 200, A::list($channels));
        }
        $this->api->answer('GET', '/api/v1/rosterTypes', 200, EventsScreenTestCase::rosterTypes());
    }

    /**
     * Script the reads the Channels form makes: one listed chat channel, the sets and the courses.
     */
    private function scriptForm(): void
    {
        $this->api->fallback('GET', '/api/v1/chatChannels', 200, A::list([
            ['etag' => '"r08e550769dadff9dfa5584116dffe430"', 'pluginId' => A::id('chatPlugin'), 'pluginName' => 'Chat', 'place' => 'C0LASER', 'name' => 'laser-cutting', 'private' => false, 'directorySyncId' => null],
        ]));
        $this->api->fallback('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->fallback('GET', '/api/v1/courses', 200, A::list([self::course()]));
    }

    /**
     * The sets of people as listPeopleSets answers them.
     *
     * @return list<array<string, mixed>>
     */
    private static function sets(): array
    {
        return [
            ['etag' => '"rf040e7c00ed6ed447163fe1e5dbac6b4"', 'set' => 'goodStandingOrGrace', 'recordType' => null, 'words' => 'members'],
            ['etag' => '"r40bce31639fc5671c0a549b404cfd9e3"', 'set' => 'completedCourse', 'recordType' => 'course', 'words' => 'the people who completed one course'],
        ];
    }

    /**
     * The course as readCourse answers it.
     *
     * @return array<string, mixed>
     */
    private static function course(): array
    {
        return [
            'id' => A::id('course'),
            'etag' => '"rbaa78d20cb7b7a1f236fa2f3a024a216"', 'name' => 'Laser cutting', 'description' => '', 'memberPrice' => null, 'nonmemberPrice' => null, 'materialsFee' => null,
            'lengthSeconds' => 7200, 'seats' => 6, 'categories' => [],
            'whoCanCome' => ['audience' => 'members', 'ageLines' => [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']]],
            'agreementsAsked' => false, 'rosterType' => 'standard', 'rosterTypeDeclared' => true, 'rosterScope' => 'registered', 'instructorEditableFields' => [], 'documents' => [],
            'access' => ['areas' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []],
            'grantedCertifications' => [], 'refreshedCertifications' => [], 'requiredCertifications' => [], 'instructorCertification' => null,
            'needsMoreInstructors' => false, 'nextClass' => null, 'yours' => null, 'retiredAt' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];
    }

    /**
     * A directory sync of the course as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name at the chat service.
     * @param  bool  $private  Whether it is private.
     * @param  ?string  $syncedAt  When its last run finished; null before the first.
     * @param  ?string  $problem  What stopped its last run; null for nothing.
     * @return array<string, mixed>
     */
    private static function channel(string $word, string $name, bool $private = false, ?string $syncedAt = null, ?string $problem = null): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"rffbeb1a2f010a2c7e38f588ae201048d"', 'pluginId' => A::id('chatPlugin'), 'pluginName' => 'Chat', 'place' => 'C0'.strtoupper($word), 'channelName' => $name, 'channelPrivate' => $private,
            'peopleSet' => ['set' => 'completedCourse', 'record' => ['id' => A::id('course'), 'etag' => '"rbaa78d20cb7b7a1f236fa2f3a024a216"', 'name' => 'Laser cutting']],
            'removesPeople' => false, 'syncedAt' => $syncedAt, 'problem' => $problem, 'createdAt' => A::MOMENT,
        ];
    }
}
