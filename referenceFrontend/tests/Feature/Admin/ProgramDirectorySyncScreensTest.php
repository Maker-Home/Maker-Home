<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\DirectorySyncs\RemoveDirectorySync;
use App\Http\Controllers\Admin\Programs\ProgramDirectorySyncCard;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListUrl;
use Tests\Feature\Admin\Sessions\SessionsScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * A program's Synced program directory card (docs/design.md SLK-4, SLK-12), with the client faked: the
 * directory syncs of the people who completed the program, read with the set and the program, and of the
 * holders of each certification it grants, read with that set and the certification, each with its channel
 * named with its chat service, the directory it follows, Last synced and Status, and Stop syncing redrawing
 * the card; with none, the button named for the one chat service, or for several, or drawn disabled for
 * none, which opens the Directory sync form with its directory fixed to the program, where the program's
 * completers are chosen from the start and the holders of a certification it grants are offered, drawn
 * disabled where it grants none, and the choice is sent with the record it names; a fixed set the form does
 * not offer refused; the card for a person who may not see directory syncs, and its presses drawn disabled
 * for one who may not manage them.
 */
final class ProgramDirectorySyncScreensTest extends AdminScreenTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    /** A key a form sent. */
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** Where the directory syncs are. */
    private const string CHANNELS = '/api/v1/directorySyncs';

    /** Where the chat services that sync channels are. */
    private const string SERVICES = '/api/v1/directorySyncTransports';

    /** What a person who manages a program's channel holds. */
    private const array MANAGES = ['events.program.view', 'messages.directorySync.view', 'messages.chatChannel.view', 'messages.directorySync.create', 'messages.directorySync.delete', 'messages.peopleSet.view', 'events.program.list'];

    public function test_the_card_lists_each_sync_of_the_program_with_its_service_and_status_read_with_the_set_and_the_program(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->scriptProgram([
            self::channel('laser', 'laser-cutting', private: true, syncedAt: A::MOMENT),
            self::channel('stuck', 'laser-old', problem: 'Chat could not be reached, or did not answer as expected. Nothing was changed, and the next sync tries again.'),
        ]);

        $page = $this->get($this->page());

        self::assertAdminPage($page);
        $card = InPlace::part((string) $page->getContent(), ProgramDirectorySyncCard::PART);
        $this->assertStringContainsString('Synced program directory', $card);
        $this->assertStringContainsString('A channel follows the people who completed this program, or the holders of a certification it grants.', $card);
        $this->assertMatchesRegularExpression('#Chat: <a href="http://localhost/admin/directory-syncs/[A-Za-z0-9]+" data-testid="programDirectorySyncLink">laser-cutting</a>.*Private.*Program directory: Laser cutting.*<time datetime="2030-01-15T09:30:00Z">.*OK.*Stop syncing#s', $card);
        $this->assertMatchesRegularExpression('#Chat: <a [^>]+>laser-old</a>.*Not yet.*Chat could not be reached, or did not answer as expected\. Nothing was changed, and the next sync tries again\.#s', $card);
        $this->assertStringNotContainsString('data-testid="addProgramDirectorySync"', $card);
        $this->assertSame([], $this->api->callsTo('GET', self::SERVICES));
        $this->assertContains('directorySyncs', explode(',', $this->api->callsTo('GET', '/api/v1/programs/'.A::id('program'))[0]['query']['include'] ?? ''), 'The program\'s syncs come with the program, as its include.');
        $this->assertSame([], $this->api->callsTo('GET', self::CHANNELS), 'No list of them is read alone.');
    }

    public function test_the_card_reads_the_syncs_of_each_certification_s_holders_and_names_the_directory_each_follows(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->scriptProgram([self::channel('laser', 'laser-cutting')], holders: [self::channel('safety', 'laser-safety', holders: true)]);

        $card = InPlace::part((string) $this->get($this->page())->assertOk()->getContent(), ProgramDirectorySyncCard::PART);

        $this->assertMatchesRegularExpression('#laser-cutting</a>.*data-testid="programDirectorySyncDirectory"[^>]*>Program directory: Laser cutting<.*laser-safety</a>.*data-testid="programDirectorySyncDirectory"[^>]*>Certification directory: Laser safety<#s', $card);
        $calls = $this->api->callsTo('GET', self::CHANNELS);
        $this->assertCount(1, $calls, 'The program\'s own come with the program; each certification\'s holders\' are read of the list.');
        $this->assertSame(['certificationHolders', A::id('safety')], [$calls[0]['query']['set'], $calls[0]['query']['recordId']]);
    }

    public function test_a_program_with_no_sync_says_so_and_offers_sync_to_the_one_service_with_its_directory_fixed(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->scriptProgram([]);

        $card = InPlace::part((string) $this->get($this->page())->assertOk()->getContent(), ProgramDirectorySyncCard::PART);

        $this->assertStringContainsString('Not synced.', $card);
        $this->assertStringContainsString('href="http://localhost/admin/directory-syncs/new?set=completedProgram&amp;programId='.A::id('program').'" data-testid="addProgramDirectorySync">Sync to Chat</a>', $card);
    }

    public function test_the_button_says_sync_to_a_channel_for_several_services_and_is_disabled_for_none(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->scriptProgram([], [self::service('chatPlugin', 'Chat'), self::service('otherChat', 'Other chat')]);
        $this->scriptProgram([], []);

        $several = InPlace::part((string) $this->get($this->page())->assertOk()->getContent(), ProgramDirectorySyncCard::PART);
        $none = $this->get($this->page());

        $this->assertStringContainsString('data-testid="addProgramDirectorySync">Sync to a channel</a>', $several);
        $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-outline-secondary" disabled title="You can&\#039;t add a directory sync until a chat plugin that syncs channels is enabled." data-testid="addProgramDirectorySync">Sync to a channel#', (string) $none->getContent());
        $none->assertSee("You can't add a directory sync until a chat plugin that syncs channels is enabled.");
    }

    public function test_add_opens_the_page_with_its_directory_fixed_to_the_program_and_back_to_the_program(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->scriptForm();
        $query = 'set=completedProgram&programId='.A::id('program');
        $from = ListUrl::FIELD.'='.rawurlencode($this->page());

        $this->from(url($this->page()))->get('/admin/directory-syncs/new?'.$query)->assertRedirect(url('/admin/directory-syncs/new').'?'.$query.'&'.$from);
        $form = $this->get('/admin/directory-syncs/new?'.$query.'&'.$from);

        self::assertAdminPage($form);
        $html = (string) $form->getContent();
        $this->assertStringContainsString('href="'.e($this->page()).'" title="Back to the page you came from" data-testid="back"', InPlace::part($html, 'directorySyncNewHead'));
        $this->assertStringContainsString('action="http://localhost/admin/directory-syncs/new?'.e($query).'&amp;'.$from.'"', $html, 'It is sent to its own address as it was opened.');
        $form->assertSee('<input type="hidden" name="'.ListUrl::FIELD.'" value="'.e($this->page()).'">', false);
        $form->assertSee('name="fixed" value="1"', false)->assertDontSee('<input type="hidden" name="set"', false);
        $form->assertSee('<input type="hidden" name="programId" value="'.A::id('program').'">', false);
        $this->assertMatchesRegularExpression('#name="programDirectory" value="completedProgram" required checked data-testid="programDirectory-completedProgram".*Program directory: Laser cutting.*Everyone who completes a class of this program is added\. Nobody is removed\.#s', $html);
        $this->assertMatchesRegularExpression('#name="programDirectory" value="certificationHolders" disabled required data-testid="programDirectory-certificationHolders".*Certification directory.*You can&\#039;t choose this until the program grants a certification\.#s', $html);
        $form->assertSee('People are added within ten minutes.');
        $form->assertDontSee('data-testid="directorySyncParts"', false)->assertDontSee('<select class="form-select" id="directorySync-programId"', false);
    }

    public function test_a_program_that_grants_a_certification_offers_its_holders_and_the_add_sends_that_set_and_goes_to_the_program(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->scriptForm(['grantedCertifications' => [['id' => A::id('safety'), 'etag' => '"r3c1d2e3f4a5b6c7d8e9f0a1b2c3d4e5f"', 'name' => 'Laser safety']]]);
        $this->api->fallback('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->respond('POST', self::CHANNELS, 201, self::channel('safety', 'laser-safety', holders: true));
        $value = 'certificationHolders:'.A::id('safety');

        $html = (string) $this->get('/admin/directory-syncs/new?set=completedProgram&programId='.A::id('program'))->assertOk()->getContent();
        $this->post('/admin/directory-syncs/new', ['channel' => 'existing', 'pluginId' => A::id('chatPlugin'), 'channelId' => [A::id('chatPlugin') => 'C0LASER'], 'fixed' => '1', 'programDirectory' => $value, 'programId' => A::id('program'), IdempotencyKeys::FIELD => self::KEY])
            ->assertRedirect(url($this->page()));

        $this->assertMatchesRegularExpression('#name="programDirectory" value="'.$value.'" required data-testid="programDirectory-'.$value.'".*Certification directory: Laser safety.*A holder is added while their certification counts, and removed and told once it does not\.#s', $html);
        $this->assertSame(['pluginId' => A::id('chatPlugin'), 'peopleSet' => ['set' => 'certificationHolders', 'recordId' => A::id('safety')], 'channelId' => 'C0LASER'], $this->api->callsTo('POST', self::CHANNELS)[0]['body']);
    }

    public function test_a_fixed_set_the_form_does_not_offer_is_refused_as_the_form_refuses_one(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->scriptForm();

        $unknown = (string) $this->get('/admin/directory-syncs/new?set=everyoneEver&programId='.A::id('program'))->assertOk()->getContent();
        $otherProgram = (string) $this->get('/admin/directory-syncs/new?set=completedProgram&programId='.A::id('elsewhere'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="directorySyncFixedRefused".*Choose who is in the channel\.#s', $unknown);
        $this->assertMatchesRegularExpression('#data-testid="directorySyncFixedRefused".*Choose the program\.#s', $otherProgram);
        $this->assertStringNotContainsString('name="fixed"', $unknown.$otherProgram);
    }

    public function test_the_fixed_add_sends_the_set_and_the_program_and_goes_to_the_program(): void
    {
        $this->signInHolding(self::MANAGES);
        $page = url($this->page());
        $new = url('/admin/directory-syncs/new').'?set=completedProgram&programId='.A::id('program').'&'.ListUrl::FIELD.'='.rawurlencode($this->page());
        $this->api->fallback('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->respond('POST', self::CHANNELS, 201, self::channel('laser', 'laser-cutting'));
        $this->api->respond('POST', self::CHANNELS, 201, self::channel('laser', 'laser-cutting'));
        $fields = ['channel' => 'existing', 'pluginId' => A::id('chatPlugin'), 'channelId' => [A::id('chatPlugin') => 'C0LASER'], 'fixed' => '1', 'programDirectory' => 'completedProgram', 'programId' => A::id('program'), IdempotencyKeys::FIELD => self::KEY];

        $this->from($new)->post('/admin/directory-syncs/new', $fields)->assertRedirect($page);
        $done = session(AdminFeedback::DONE);
        $unfixed = $this->from($new)->post('/admin/directory-syncs/new', ['fixed' => ''] + $fields);

        $sent = $this->api->callsTo('POST', self::CHANNELS);
        $this->assertSame(['pluginId' => A::id('chatPlugin'), 'peopleSet' => ['set' => 'completedProgram', 'recordId' => A::id('program')], 'channelId' => 'C0LASER'], $sent[0]['body']);
        $this->assertSame(self::KEY, $sent[0]['headers']['Idempotency-Key']);
        $this->assertNull($done);
        $unfixed->assertRedirect(url('/admin/directory-syncs'));
    }

    public function test_a_refused_fixed_add_opens_the_form_fixed_again_keeping_where_it_was_opened_from(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->fallback('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->respond('POST', self::CHANNELS, 409, A::refusal('channelAlreadySynced', 'That channel is synced already.'));
        $this->api->respond('POST', self::CHANNELS, 409, A::refusal('channelAlreadySynced', 'That channel is synced already.'));
        $from = ListUrl::FIELD.'='.rawurlencode($this->page());
        $fields = ['channel' => 'existing', 'pluginId' => A::id('chatPlugin'), 'channelId' => [A::id('chatPlugin') => 'C0LASER'], 'fixed' => '1', 'programDirectory' => 'completedProgram', 'programId' => A::id('program'), IdempotencyKeys::FIELD => self::KEY];

        $this->post('/admin/directory-syncs/new?'.$from, $fields)->assertRedirect('/admin/directory-syncs/new?set=completedProgram&programId='.A::id('program').'&'.$from);
        $this->post('/admin/directory-syncs/new', [ListUrl::FIELD => $this->page()] + $fields)->assertRedirect('/admin/directory-syncs/new?set=completedProgram&programId='.A::id('program').'&'.$from);
    }

    public function test_stop_syncing_redraws_the_card_in_place(): void
    {
        $this->signInHolding(self::MANAGES);
        $page = url($this->page());
        $this->scriptProgram([self::channel('laser', 'laser-cutting')]);
        $this->api->respond('DELETE', self::CHANNELS.'/'.A::id('laser'), 204);
        $this->scriptProgram([]);

        $card = InPlace::part((string) $this->get($page)->assertOk()->getContent(), ProgramDirectorySyncCard::PART);
        $this->call('DELETE', '/admin/directory-syncs/'.A::id('laser'), ['etag' => self::TAG, RemoveDirectorySync::CHANNEL_NAME => 'laser-cutting', 'programId' => A::id('program')], [], [], InPlace::pressed(ProgramDirectorySyncCard::PART, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ProgramDirectorySyncCard::PART))->assertOk()->getContent();

        $this->assertStringContainsString('Stop syncing laser-cutting?', $card);
        $this->assertStringContainsString('The Chat channel and everyone in it stay. Nobody is added or removed any more.', $card);
        $this->assertStringContainsString('data-mh-target="programDirectorySync"', $card);
        $this->assertStringContainsString('<input type="hidden" name="programId" value="'.A::id('program').'">', $card);
        $this->assertStringContainsString('Not synced.', InPlace::part($html, ProgramDirectorySyncCard::PART));
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_each_rows_delete_sends_its_own_tag_and_after_a_change_since_only_the_refused_row_keeps_the_tag_it_sent(): void
    {
        $this->signInHolding(self::MANAGES);
        $page = url($this->page());
        $drawn = '"r00000000000000000000000000000001"';
        $other = '"r00000000000000000000000000000002"';
        $this->scriptProgram([['etag' => $drawn] + self::channel('laser', 'laser-cutting'), ['etag' => $other] + self::channel('wood', 'woodshop')]);
        $this->api->respond('DELETE', self::CHANNELS.'/'.A::id('laser'), 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->scriptProgram([['etag' => '"r0000000000000000000000000000beef"'] + self::channel('laser', 'laser-cutting'), ['etag' => $other] + self::channel('wood', 'woodshop')]);
        $rowTag = static fn (string $html, string $word): string => preg_match('#action="[^"]*/admin/directory-syncs/'.A::id($word).'".*?name="etag" value="([^"]*)"#s', $html, $found) === 1 ? html_entity_decode($found[1]) : '';

        $first = InPlace::part((string) $this->get($page)->assertOk()->getContent(), ProgramDirectorySyncCard::PART);
        $this->call('DELETE', '/admin/directory-syncs/'.A::id('laser'), ['etag' => $rowTag($first, 'laser'), RemoveDirectorySync::DIRECTORY_SYNC => A::id('laser'), 'programId' => A::id('program')], [], [], InPlace::pressed(ProgramDirectorySyncCard::PART, $page))
            ->assertRedirect($page);
        $card = InPlace::part((string) $this->get($page, InPlace::read(ProgramDirectorySyncCard::PART))->assertOk()->getContent(), ProgramDirectorySyncCard::PART);

        $this->assertSame([$drawn, $other], [$rowTag($first, 'laser'), $rowTag($first, 'wood')]);
        $this->assertSame($drawn, $this->api->callsTo('DELETE', self::CHANNELS.'/'.A::id('laser'))[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('Someone changed this since you opened it. Open it again and make your change there.', $card);
        $this->assertSame([$drawn, $other], [$rowTag($card, 'laser'), $rowTag($card, 'wood')], 'The refused row keeps the tag it sent; the other carries its own.');
    }

    public function test_the_card_says_who_may_not_see_directory_syncs_cannot_and_reads_none(): void
    {
        $this->signInHolding(['events.program.view']);
        $this->scriptProgram(null);

        $card = InPlace::part((string) $this->get($this->page())->assertOk()->getContent(), ProgramDirectorySyncCard::PART);

        $this->assertStringContainsString("You can't see directory syncs.", $card);
        $this->assertSame([], $this->api->callsTo('GET', self::CHANNELS));
        $this->assertSame([], $this->api->callsTo('GET', self::SERVICES));
    }

    public function test_sync_and_stop_syncing_are_drawn_disabled_for_who_may_see_but_not_manage_directory_syncs(): void
    {
        $this->signInHolding(['events.program.view', 'messages.directorySync.view']);
        $this->scriptProgram([]);
        $this->signInHolding(['events.program.view', 'messages.directorySync.view']);
        $this->scriptProgram([self::channel('laser', 'laser-cutting')]);

        $empty = $this->get($this->page());
        $listed = $this->get($this->page());

        self::assertControlDisabled($empty, 'addProgramDirectorySync');
        self::assertControlDisabled($listed, 'stopProgramDirectorySync');
    }

    /**
     * The program's page.
     */
    private function page(): string
    {
        return '/admin/programs/'.A::id('program');
    }

    /**
     * Script the reads of one drawing of the program's page.
     *
     * @param  ?list<array<string, mixed>>  $channels  The syncs listDirectorySyncs answers; null where the page reads none.
     * @param  ?list<array<string, mixed>>  $services  The chat services that sync channels, read where the program has no sync; one unless given.
     * @param  ?list<array<string, mixed>>  $holders  The syncs of the holders of the one certification the program then grants, Laser safety; null where it grants none.
     */
    private function scriptProgram(?array $channels, ?array $services = null, ?array $holders = null): void
    {
        $this->api->respond('GET', '/api/v1/programs/'.A::id('program'), 200, $holders === null ? self::program() : self::program(['grantedCertifications' => [['id' => A::id('safety'), 'etag' => '"r3c1d2e3f4a5b6c7d8e9f0a1b2c3d4e5f"', 'name' => 'Laser safety']]]));
        $this->api->respond('GET', '/api/v1/programs/'.A::id('program').'/instructors', 200, A::list([]));
        if ($channels !== null) {
            $this->api->respond('GET', self::CHANNELS, 200, A::list($channels));
        }
        if ($channels !== null && $holders !== null) {
            $this->api->respond('GET', self::CHANNELS, 200, A::list($holders));
        }
        if ($channels === []) {
            $this->api->respond('GET', self::SERVICES, 200, A::list($services ?? [self::service('chatPlugin', 'Chat')]));
        }
        $this->api->respond('GET', '/api/v1/rosterTypes', 200, SessionsScreenTestCase::rosterTypes());
    }

    /**
     * Script the reads the Directory sync form makes: one chat service, one listed chat channel, the sets, the programs and the program.
     *
     * @param  array<string, mixed>  $program  What the program's read answers in place of its usual fields.
     */
    private function scriptForm(array $program = []): void
    {
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('program'), 200, self::program($program));
        $this->api->fallback('GET', self::SERVICES, 200, A::list([self::service('chatPlugin', 'Chat')]));
        $this->api->fallback('GET', '/api/v1/chatChannels', 200, A::list([
            ['etag' => '"r08e550769dadff9dfa5584116dffe430"', 'plugin' => ['id' => A::id('chatPlugin'), 'etag' => '"r5435d98aa161912cf3e9823677396231"', 'name' => 'Chat'], 'channelId' => 'C0LASER', 'name' => 'laser-cutting', 'private' => false, 'directorySyncId' => null],
        ]));
        $this->api->fallback('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([self::program()]));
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
            ['etag' => '"r40bce31639fc5671c0a549b404cfd9e3"', 'set' => 'completedProgram', 'recordType' => 'program', 'words' => 'the people who completed one program'],
            ['etag' => '"r50bce31639fc5671c0a549b404cfd9e4"', 'set' => 'certificationHolders', 'recordType' => 'certification', 'words' => 'the holders of one certification'],
        ];
    }

    /**
     * A chat service that syncs channels, as listDirectorySyncTransports answers it.
     *
     * @param  string  $word  The word its plugin's id is made from.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function service(string $word, string $name): array
    {
        return ['etag' => '"r5e7a1c2b3d4e5f60718293a4b5c6d7e8"', 'pluginId' => A::id($word), 'name' => $name];
    }

    /**
     * The program as readProgram answers it.
     *
     * @param  array<string, mixed>  $fields  What it answers in place of its usual fields.
     * @return array<string, mixed>
     */
    private static function program(array $fields = []): array
    {
        return $fields + [
            'id' => A::id('program'),
            'etag' => '"rbaa78d20cb7b7a1f236fa2f3a024a216"', 'name' => 'Laser cutting', 'description' => '', 'pricingLevels' => PricingLevelAnswers::one(null, null, null),
            'lengthSeconds' => 7200, 'seats' => 6, 'categories' => [],
            'whoCanCome' => ['audience' => 'members', 'ageLines' => [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']]],
            'rosterType' => 'standard', 'rosterTypeDeclared' => true, 'itemIds' => [], 'keepsMaterialsFee' => false, 'rosterScope' => 'registered', 'instructorEditableFields' => [], 'documents' => [],
            'access' => ['areas' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []],
            'descriptionText' => '', 'type' => 'class', 'agreementsAsked' => true, 'registration' => 'here', 'effectiveTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false], 'sessionReviewPictures' => [], 'grantedCertifications' => [], 'refreshedCertifications' => [], 'requiredCertifications' => [],
            'needsMoreInstructors' => false, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];
    }

    /**
     * A directory sync of the program as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name at the chat service.
     * @param  bool  $private  Whether it is private.
     * @param  ?string  $syncedAt  When its last run finished; null before the first.
     * @param  ?string  $problem  What stopped its last run; null for nothing.
     * @param  bool  $holders  Whether it follows the holders of Laser safety in place of the program's completers.
     * @return array<string, mixed>
     */
    private static function channel(string $word, string $name, bool $private = false, ?string $syncedAt = null, ?string $problem = null, bool $holders = false): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"rffbeb1a2f010a2c7e38f588ae201048d"', 'plugin' => ['id' => A::id('chatPlugin'), 'etag' => '"r5435d98aa161912cf3e9823677396231"', 'name' => 'Chat'], 'channelId' => 'C0'.strtoupper($word), 'channelName' => $name, 'channelPrivate' => $private,
            'peopleSet' => $holders
                ? ['set' => 'certificationHolders', 'record' => ['id' => A::id('safety'), 'etag' => '"r3c1d2e3f4a5b6c7d8e9f0a1b2c3d4e5f"', 'name' => 'Laser safety']]
                : ['set' => 'completedProgram', 'record' => ['id' => A::id('program'), 'etag' => '"rbaa78d20cb7b7a1f236fa2f3a024a216"', 'name' => 'Laser cutting']],
            'removesPeople' => $holders, 'syncedAt' => $syncedAt, 'problem' => $problem, 'createdAt' => A::MOMENT,
        ];
    }
}
