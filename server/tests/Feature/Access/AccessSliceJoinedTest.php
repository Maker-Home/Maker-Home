<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Services\Access\CredentialResolvers;
use App\Support\ActedBy;
use Database\Fixtures\AccessBenchFixture;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\TableText;

/**
 * The first slice of access joined end to end, on the merged parts and with no stand-in (docs/design.md
 * ACC-1, ACC-3, ACC-4, ACC-8, API-22, INT-14, SEC-10, LOG-3): the bench's samples are checked by their
 * cards with the bench's key and answered as the reader's contract writes each row; a text of the shape a
 * printed code had is nobody's, as any unknown text is; a member's badge is allowed, is nobody's once its
 * person is merged away, and is refused while its person is suspended; every type of credential has its
 * resolver; nothing scanned is kept; a key reads its own state, its words and what it last said of
 * itself; and a role that views access is refused the check.
 */
final class AccessSliceJoinedTest extends AccessTestCase
{
    /** What the bench's reader says of itself. */
    private const string USER_AGENT = 'makerhome-reader/1.4.0';

    /** Each bench person's answer by their key, all seven fields, as section 3.2 of the reader's contract writes them. */
    private const array BENCH_ANSWERS = [
        AccessBenchFixture::GOOD_STANDING => ['allowed' => true, 'reason' => '', 'line1' => 'Ansel Sample', 'line2' => 'Go ahead', 'sessionId' => '', 'seconds' => 0, 'missingAgreements' => []],
        AccessBenchFixture::IN_GRACE => ['allowed' => true, 'reason' => '', 'line1' => 'Bruno Sample', 'line2' => 'Payment overdue', 'sessionId' => '', 'seconds' => 0, 'missingAgreements' => []],
        AccessBenchFixture::SUSPENDED => ['allowed' => false, 'reason' => 'suspended', 'line1' => 'Access suspended', 'line2' => 'Ask an admin', 'sessionId' => '', 'seconds' => 0, 'missingAgreements' => []],
        AccessBenchFixture::NO_MEMBERSHIP => ['allowed' => false, 'reason' => 'noMembership', 'line1' => 'No membership', 'line2' => 'Join to use this', 'sessionId' => '', 'seconds' => 0, 'missingAgreements' => []],
        AccessBenchFixture::NOT_JOINED_YET => ['allowed' => false, 'reason' => 'membershipPending', 'line1' => 'Not a member yet', 'line2' => 'Finish joining', 'sessionId' => '', 'seconds' => 0, 'missingAgreements' => []],
        AccessBenchFixture::LAPSED => ['allowed' => false, 'reason' => 'membershipLapsed', 'line1' => 'Dues not paid', 'line2' => 'Pay to use this', 'sessionId' => '', 'seconds' => 0, 'missingAgreements' => []],
    ];

    /** The answer to a code that is nobody's. */
    private const array UNKNOWN = ['allowed' => false, 'reason' => 'credentialUnknown', 'line1' => 'Code not known', 'line2' => 'Ask for a new one', 'sessionId' => '', 'seconds' => 0, 'missingAgreements' => []];

    /** The own-state read of a general key named Sample reader, which stands for no hardware, byte for byte. */
    private const string NO_HARDWARE = '{"name":"Sample reader","grantedPermissions":["access.access.check","access.toolSession.end"],"heartbeatIntervalSeconds":null,"expiresAt":null,"hardware":null}';

    /** What the bench reader is told to show, as its own read writes it, byte for byte. */
    private const string BENCH_SCREEN = '"screen":{"layout":"welcome","values":{"heading":"Welcome","place":"Sample place","link":"https://example.org","note":"Scan your code here"},"url":null}';

    /** What a reader with no words set is told to show, as its own read writes it: values is {} and never []. */
    private const string NO_SCREEN = '"screen":{"layout":"","values":{},"url":null}';

    public function test_the_slice_joined_answers_as_the_readers_contract_says_and_keeps_nothing_scanned(): void
    {
        $this->assertSame(
            AccessCredentialType::cases(),
            $this->app->make(CredentialResolvers::class)->types(),
            'Every type of credential has its resolver in the booted application.',
        );
        $this->app->make(AccessBenchFixture::class)->bench();
        $bench = ['MH-Integration-Key' => AccessBenchFixture::KEY, 'User-Agent' => self::USER_AGENT];
        $texts = [];

        foreach (self::BENCH_ANSWERS as $key => $answer) {
            $this->assertSame($answer, $this->check(AccessBenchFixture::CARDS[$key], $bench)->assertStatus(200)->json(), AccessBenchFixture::PEOPLE[$key][1]);
        }
        $nobody = [];
        foreach ([$this->formerPrintedCode(), $this->newCode(), 'plain text that is no code'] as $text) {
            $texts[] = $text;
            $before = $this->lastRecord();
            $this->assertSame(self::UNKNOWN, $this->check($text, $bench)->assertStatus(200)->json());
            $written = $this->recordsAfter($before);
            $this->assertCount(1, $written);
            $nobody[] = array_diff_key($written[0]->getAttributes(), array_flip(['id', 'public_id', 'checked_at', 'created_at', 'updated_at']));
        }
        $this->assertSame([$nobody[0], $nobody[0]], [$nobody[1], $nobody[2]], 'A text of the shape a printed code had, a code never made and plain text are recorded alike.');

        $admin = $this->admin([...self::everyPermissionOf([Area::System, Area::Access]), Permission::MembersPersonView]);
        // The people the test makes are checked at a reader of its own, placed in no area, so that nothing a
        // load of the samples left on the bench's building (the orientation it marks as required) is asked
        // of them.
        $reader = [...$this->setUpReader($admin['headers'])['headers'], 'User-Agent' => self::USER_AGENT];
        $member = $this->states->inGoodStanding('Sample Made Member');
        $texts[] = $code = $this->codeOf($member);
        $this->assertSame(['allowed' => true, 'reason' => '', 'line1' => 'Sample Made Member', 'line2' => 'Go ahead', 'sessionId' => '', 'seconds' => 0, 'missingAgreements' => []], ApiTestCase::withoutTags($this->check($code, $reader)->json()));

        $merged = $this->states->inGoodStanding('Sample Merged Member');
        $kept = $this->states->inGoodStanding('Sample Kept Person');
        $texts[] = $mergedCode = $this->codeOf($merged);
        $this->assertSame('Sample Merged Member', $this->check($mergedCode, $reader)->json('line1'));
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));
        $texts[] = $afterMerge = $this->codeOf($merged);
        $this->assertSame(self::UNKNOWN, $this->check($afterMerge, $reader)->assertStatus(200)->json(), 'A badge\'s code that names the person merged away is nobody\'s.');

        $suspended = $this->states->inGoodStanding('Sample Suspended Member');
        $suspensions = $this->app->make(SuspensionRepository::class);
        $this->assertInstanceOf(Suspension::class, DB::transaction(static fn (): mixed => $suspensions->suspend($suspended, 'Sample suspension.', ActedBy::person($admin['person']))));
        $texts[] = $suspendedCode = $this->codeOf($suspended);
        $this->assertSame(self::BENCH_ANSWERS[AccessBenchFixture::SUSPENDED], $this->check($suspendedCode, $reader)->json());
        $this->assertTrue(DB::transaction(static fn (): bool => $suspensions->reinstate($suspended, ActedBy::person($admin['person']))));
        $texts[] = $reinstatedCode = $this->codeOf($suspended);
        $this->assertSame(['allowed' => true, 'reason' => '', 'line1' => 'Sample Suspended Me…', 'line2' => 'Go ahead', 'sessionId' => '', 'seconds' => 0, 'missingAgreements' => []], ApiTestCase::withoutTags($this->check($reinstatedCode, $reader)->json()), 'Allowed again once reinstated.');

        /** @var list<string> $tables */
        $tables = DB::table('information_schema.tables')->where('table_schema', DB::raw('current_schema()'))->where('table_type', 'BASE TABLE')->orderBy('table_name')->pluck('table_name')->all();
        $this->assertNotContains('printed_codes', $tables, 'The printed code keeps no table.');
        $this->assertContains('access_records', $tables);
        $logged = json_encode($this->log->entries(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->assertTrue($this->log->has('info', 'Access checked'));
        foreach ($texts as $text) {
            $this->assertFalse(TableText::anyHolds($tables, $text), 'No table holds a text scanned.');
            $this->assertFalse(TableText::anyHolds($tables, hash('sha256', $text)), 'Nor a fingerprint of it.');
            $this->assertStringNotContainsString($text, $logged, 'No log line holds a text scanned.');
        }
    }

    public function test_the_bench_member_under_16_is_let_in_only_once_their_guardian_has_scanned_and_a_second_load_adds_nothing(): void
    {
        $this->freezeTime();
        $bench = $this->app->make(AccessBenchFixture::class);
        $bench->bench();
        $signatures = DB::table('agreement_signatures')->count();
        $people = DB::table('people')->count();
        $bench->bench();
        $headers = ['MH-Integration-Key' => AccessBenchFixture::KEY, 'User-Agent' => self::USER_AGENT];
        // The bench people are the run's, and another test may have scanned the guardian a moment ago.
        $this->travel(1)->days();
        $young = $bench->personOf(AccessBenchFixture::UNDER_16);
        $this->assertInstanceOf(Person::class, $young);

        $this->assertSame($signatures, DB::table('agreement_signatures')->count(), 'A second load signs nothing again.');
        $this->assertSame($people, DB::table('people')->count(), 'A second load makes nobody again.');
        $this->assertSame(['allowed' => false, 'reason' => 'guardianRequired', 'line1' => 'Guardian needed', 'line2' => 'Guardian scans first', 'sessionId' => '', 'seconds' => 0, 'missingAgreements' => []], ApiTestCase::withoutTags($this->check($this->codeOf($young), $headers)->json()));
        $this->assertSame(self::BENCH_ANSWERS[AccessBenchFixture::GOOD_STANDING], $this->check(AccessBenchFixture::CARDS[AccessBenchFixture::GOOD_STANDING], $headers)->json(), 'The guardian scans their card.');
        $this->assertSame(['allowed' => true, 'reason' => '', 'line1' => 'Gemma Sample', 'line2' => 'Go ahead', 'sessionId' => '', 'seconds' => 0, 'missingAgreements' => []], ApiTestCase::withoutTags($this->check($this->codeOf($young), $headers)->json()));
    }

    public function test_a_key_reads_its_own_state_and_its_words_and_shows_what_it_last_said_of_itself(): void
    {
        $this->app->make(AccessBenchFixture::class)->bench();
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $this->travel(2)->minutes();

        $read = $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: ['MH-Integration-Key' => AccessBenchFixture::KEY, 'User-Agent' => self::USER_AGENT]);

        $read->assertStatus(200);
        $this->assertSame(['etag', 'name', 'grantedPermissions', 'heartbeatIntervalSeconds', 'expiresAt', 'hardware'], array_keys((array) $read->json()));
        $read->assertJsonPath('name', 'Sample reader')->assertJsonPath('grantedPermissions', ['access.access.check', 'access.toolSession.end'])->assertJsonPath('hardware.name', 'Sample reader')
            ->assertJsonPath('hardware.type', 'reader')->assertJsonPath('hardware.state', 'online');
        $this->assertStringContainsString(self::BENCH_SCREEN, (string) $read->getContent(), 'The bench reader, with its sample words.');
        $benchId = (string) DB::table('integration_keys')->where('name', AccessBenchFixture::KEY_NAME)->whereNull('revoked_at')->orderByDesc('id')->value('public_id');
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$benchId, headers: $admin['headers'])->assertStatus(200)
            ->assertJsonPath('clientName', 'makerhome-reader')->assertJsonPath('clientVersion', '1.4.0');

        $plain = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Sample reader', 'permissions' => ['access.access.check', 'access.toolSession.end']], $admin['headers'])->assertStatus(201);
        $plainKey = ['MH-Integration-Key' => (string) $plain->json('key')];
        $this->assertSame(json_decode(self::NO_HARDWARE, true), self::withoutTags($this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $plainKey)->assertStatus(200)->json()), 'A key that stands for no hardware.');
        $reader = $this->setUpReader($admin['headers']);
        $this->assertStringContainsString(self::NO_SCREEN, (string) $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $reader['headers'])->assertStatus(200)->getContent());
        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$plain->json('integrationKey.id'), headers: $this->withTagOf('/api/v1/integrationKeys/'.$plain->json('integrationKey.id'), $admin['headers']))->assertSuccessful();
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $plainKey)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_a_role_that_views_access_is_refused_the_check(): void
    {
        $viewer = $this->admin([...self::everyPermissionOf([Area::Access], except: [Permission::AccessAccessCheck]), Permission::MembersPersonView]);
        $maker = $this->admin();
        $member = $this->states->inGoodStanding();

        $this->check($this->codeOf($member), $viewer['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.access.check');
        $this->assertTrue($this->check($this->codeOf($member), $maker['headers'])->json('allowed'), 'A role that manages access is answered.');
    }
}
