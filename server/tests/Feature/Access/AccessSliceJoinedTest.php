<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\Suspensions;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Services\Access\CredentialResolvers;
use App\Support\ActedBy;
use App\Support\PrintedCodes\PrintedCodeText;
use Database\Fixtures\AccessBenchFixture;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\TableText;

/**
 * The first slice of access joined end to end, on the merged parts and with no stand-in (docs/design.md
 * ACC-1, ACC-3, ACC-4, ACC-8, API-22, INT-14, SEC-10, LOG-3): the bench's samples are checked with the
 * bench's key and answered as the reader's contract writes each row; a code an admin makes through the
 * operation is allowed, unknown once revoked, follows its person through a merge, and is refused while its
 * person is suspended; every type of credential has its resolver; nothing scanned is kept; a key reads its
 * own state, its words and what it last said of itself; and a role that views access lists codes and does
 * nothing else.
 */
final class AccessSliceJoinedTest extends AccessTestCase
{
    /** What the bench's reader says of itself. */
    private const string USER_AGENT = 'makerhome-reader/1.4.0';

    /** Each bench code's answer, all six fields, as section 3.2 of the reader's contract writes them. */
    private const array BENCH_ANSWERS = [
        AccessBenchFixture::GOOD_STANDING => ['allowed' => true, 'reason' => '', 'line1' => 'Ansel Sample', 'line2' => 'Go ahead', 'sessionId' => '', 'seconds' => 0],
        AccessBenchFixture::IN_GRACE => ['allowed' => true, 'reason' => '', 'line1' => 'Bruno Sample', 'line2' => 'Payment overdue', 'sessionId' => '', 'seconds' => 0],
        AccessBenchFixture::SUSPENDED => ['allowed' => false, 'reason' => 'suspended', 'line1' => 'Access suspended', 'line2' => 'Ask an admin', 'sessionId' => '', 'seconds' => 0],
        AccessBenchFixture::NO_MEMBERSHIP => ['allowed' => false, 'reason' => 'noMembership', 'line1' => 'No membership', 'line2' => 'Join to use this', 'sessionId' => '', 'seconds' => 0],
        AccessBenchFixture::NOT_JOINED_YET => ['allowed' => false, 'reason' => 'membershipPending', 'line1' => 'Not a member yet', 'line2' => 'Finish joining', 'sessionId' => '', 'seconds' => 0],
        AccessBenchFixture::LAPSED => ['allowed' => false, 'reason' => 'membershipLapsed', 'line1' => 'Dues not paid', 'line2' => 'Pay to use this', 'sessionId' => '', 'seconds' => 0],
    ];

    /** The answer to a code that is nobody's. */
    private const array UNKNOWN = ['allowed' => false, 'reason' => 'credentialUnknown', 'line1' => 'Code not known', 'line2' => 'Ask for a new one', 'sessionId' => '', 'seconds' => 0];

    /** The own-state read of a general key named Sample reader, which stands for no hardware, byte for byte. */
    private const string NO_HARDWARE = '{"name":"Sample reader","permissionsHeld":["access.check.start"],"heartbeatIntervalSeconds":null,"expiresAt":null,"hardware":null}';

    /** What the bench reader is told to show, as its own read writes it, byte for byte. */
    private const string BENCH_SCREEN = '"screen":{"layout":"welcome","values":{"heading":"Welcome","place":"Sample place","link":"https://example.org","note":"Scan your code here"}}';

    /** What a reader with no words set is told to show, as its own read writes it: values is {} and never []. */
    private const string NO_SCREEN = '"screen":{"layout":"","values":{}}';

    public function test_the_slice_joined_answers_as_the_readers_contract_says_and_keeps_nothing_scanned(): void
    {
        $this->assertSame(
            AccessCredentialType::cases(),
            $this->app->make(CredentialResolvers::class)->types(),
            'Every type of credential has its resolver in the booted application.',
        );
        $this->app->make(AccessBenchFixture::class)->bench();
        $bench = ['MH-Integration-Key' => AccessBenchFixture::KEY, 'User-Agent' => self::USER_AGENT];
        $texts = [...array_keys(self::BENCH_ANSWERS), AccessBenchFixture::REVOKED];

        foreach (self::BENCH_ANSWERS as $code => $answer) {
            $this->assertSame($answer, $this->check($code, $bench)->assertStatus(200)->json(), AccessBenchFixture::PEOPLE[$code][1]);
        }
        $nobody = [];
        foreach ([AccessBenchFixture::REVOKED, $this->newCode(), 'plain text that is no code'] as $text) {
            $before = $this->lastRecord();
            $this->assertSame(self::UNKNOWN, $this->check($text, $bench)->assertStatus(200)->json());
            $written = $this->recordsAfter($before);
            $this->assertCount(1, $written);
            $nobody[] = array_diff_key($written[0]->getAttributes(), array_flip(['id', 'public_id', 'checked_at', 'created_at', 'updated_at']));
        }
        $this->assertSame([$nobody[0], $nobody[0]], [$nobody[1], $nobody[2]], 'The revoked code, a code never made and plain text are recorded alike.');

        $admin = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage, Area::Members->value => Level::View]);
        // The codes the test makes are checked at a reader of its own, placed in no area, so that nothing a
        // load of the samples left on the bench's building (the orientation it marks as required) is asked
        // of the members the test makes.
        $reader = [...$this->setUpReader($admin['headers'])['headers'], 'User-Agent' => self::USER_AGENT];
        $member = $this->states->inGoodStanding('Sample Made Member');
        $made = $this->makeCode($member, $admin['headers']);
        $texts[] = $made['code'];
        $this->assertSame(['allowed' => true, 'reason' => '', 'line1' => 'Sample Made Member', 'line2' => 'Go ahead', 'sessionId' => '', 'seconds' => 0], ApiTestCase::withoutTags($this->check($made['code'], $reader)->json()));
        $this->callOperation('DELETE', $this->codesPath($member).'/'.$made['id'], headers: $admin['headers'])->assertStatus(200);
        $this->assertSame(self::UNKNOWN, $this->check($made['code'], $reader)->assertStatus(200)->json(), 'Revoked, it is nobody\'s.');

        $merged = $this->states->inGoodStanding('Sample Merged Member');
        $kept = $this->states->inGoodStanding('Sample Kept Person');
        $mergedCode = $this->makeCode($merged, $admin['headers'])['code'];
        $texts[] = $mergedCode;
        $this->assertSame('Sample Merged Member', $this->check($mergedCode, $reader)->json('line1'));
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));
        $this->assertSame(['allowed' => true, 'reason' => '', 'line1' => 'Sample Kept Person', 'line2' => 'Go ahead', 'sessionId' => '', 'seconds' => 0], ApiTestCase::withoutTags($this->check($mergedCode, $reader)->json()), 'It answers for the person kept.');

        $suspended = $this->states->inGoodStanding('Sample Suspended Member');
        $suspendedCode = $this->makeCode($suspended, $admin['headers'])['code'];
        $texts[] = $suspendedCode;
        $suspensions = $this->app->make(Suspensions::class);
        $this->assertInstanceOf(Suspension::class, DB::transaction(static fn (): mixed => $suspensions->suspend($suspended, 'Sample suspension.', ActedBy::person($admin['person']))));
        $this->assertSame(self::BENCH_ANSWERS[AccessBenchFixture::SUSPENDED], $this->check($suspendedCode, $reader)->json());
        $this->assertTrue(DB::transaction(static fn (): bool => $suspensions->reinstate($suspended, ActedBy::person($admin['person']))));
        $this->assertSame(['allowed' => true, 'reason' => '', 'line1' => 'Sample Suspended Me…', 'line2' => 'Go ahead', 'sessionId' => '', 'seconds' => 0], ApiTestCase::withoutTags($this->check($suspendedCode, $reader)->json()), 'Allowed again once reinstated.');

        /** @var list<string> $tables */
        $tables = DB::table('information_schema.tables')->where('table_schema', DB::raw('current_schema()'))->where('table_type', 'BASE TABLE')->orderBy('table_name')->pluck('table_name')->all();
        $this->assertContains('printed_codes', $tables);
        $this->assertContains('access_records', $tables);
        $logged = json_encode($this->log->entries(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->assertTrue($this->log->has('info', 'Access checked'));
        foreach ($texts as $text) {
            $this->assertFalse(TableText::anyHolds($tables, substr($text, strlen(PrintedCodeText::PREFIX))), 'No table holds a code\'s text.');
            $this->assertSame(1, DB::table('printed_codes')->where('fingerprint', hash('sha256', $text))->count(), 'Its record keeps the fingerprint alone.');
            $this->assertStringNotContainsString(substr($text, strlen(PrintedCodeText::PREFIX)), $logged, 'No log line holds a code\'s text.');
        }
    }

    public function test_the_bench_member_under_16_is_let_in_only_once_their_guardian_has_scanned_and_a_second_load_adds_nothing(): void
    {
        $this->freezeTime();
        $bench = $this->app->make(AccessBenchFixture::class);
        $bench->bench();
        $signatures = DB::table('agreement_signatures')->count();
        $bench->bench();
        $headers = ['MH-Integration-Key' => AccessBenchFixture::KEY, 'User-Agent' => self::USER_AGENT];
        // The bench people are the run's, and another test may have scanned the guardian a moment ago.
        $this->travel(1)->days();

        $this->assertSame($signatures, DB::table('agreement_signatures')->count(), 'A second load signs nothing again.');
        $this->assertSame(['allowed' => false, 'reason' => 'guardianRequired', 'line1' => 'Guardian needed', 'line2' => 'Guardian scans first', 'sessionId' => '', 'seconds' => 0], ApiTestCase::withoutTags($this->check(AccessBenchFixture::UNDER_16, $headers)->json()));
        $this->assertSame(self::BENCH_ANSWERS[AccessBenchFixture::GOOD_STANDING], $this->check(AccessBenchFixture::GOOD_STANDING, $headers)->json(), 'The guardian scans.');
        $this->assertSame(['allowed' => true, 'reason' => '', 'line1' => 'Gemma Sample', 'line2' => 'Go ahead', 'sessionId' => '', 'seconds' => 0], ApiTestCase::withoutTags($this->check(AccessBenchFixture::UNDER_16, $headers)->json()));
    }

    public function test_a_key_reads_its_own_state_and_its_words_and_shows_what_it_last_said_of_itself(): void
    {
        $this->app->make(AccessBenchFixture::class)->bench();
        $admin = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage]);
        $this->travel(2)->minutes();

        $read = $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: ['MH-Integration-Key' => AccessBenchFixture::KEY, 'User-Agent' => self::USER_AGENT]);

        $read->assertStatus(200);
        $this->assertSame(['etag', 'name', 'permissionsHeld', 'heartbeatIntervalSeconds', 'expiresAt', 'hardware'], array_keys((array) $read->json()));
        $read->assertJsonPath('name', 'Sample reader')->assertJsonPath('permissionsHeld', ['access.check.start'])->assertJsonPath('hardware.name', 'Sample reader')
            ->assertJsonPath('hardware.type', 'reader')->assertJsonPath('hardware.state', 'online')->assertJsonPath('hardware.setUpExpiresAt', null)->assertJsonPath('hardware.demonstration', null);
        $this->assertStringContainsString(self::BENCH_SCREEN, (string) $read->getContent(), 'The bench reader, with its sample words.');
        $benchId = (string) DB::table('integration_keys')->where('name', AccessBenchFixture::KEY_NAME)->whereNull('revoked_at')->orderByDesc('id')->value('public_id');
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$benchId, headers: $admin['headers'])->assertStatus(200)
            ->assertJsonPath('clientName', 'makerhome-reader')->assertJsonPath('clientVersion', '1.4.0');

        $plain = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Sample reader', 'permissions' => ['access.check.start']], $admin['headers'])->assertStatus(201);
        $plainKey = ['MH-Integration-Key' => (string) $plain->json('key')];
        $this->assertSame(json_decode(self::NO_HARDWARE, true), self::withoutTags($this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $plainKey)->assertStatus(200)->json()), 'A key that stands for no hardware.');
        $reader = $this->setUpReader($admin['headers']);
        $this->assertStringContainsString(self::NO_SCREEN, (string) $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $reader['headers'])->assertStatus(200)->getContent());
        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$plain->json('integrationKey.id'), headers: $admin['headers'])->assertSuccessful();
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $plainKey)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_a_role_that_views_access_lists_codes_and_is_refused_making_revoking_and_the_check(): void
    {
        $maker = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage, Area::Members->value => Level::View]);
        $viewer = $this->admin([Area::Access->value => Level::View, Area::Members->value => Level::View]);
        $member = $this->states->inGoodStanding();
        $made = $this->makeCode($member, $maker['headers']);

        $this->callOperation('GET', $this->codesPath($member), headers: $viewer['headers'])->assertStatus(200)->assertJsonPath('items.0.id', $made['id']);
        $this->callOperation('POST', $this->codesPath($member), ['label' => 'Sample tag'], $viewer['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', $this->codesPath($member).'/'.$made['id'], headers: $viewer['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->check($made['code'], $viewer['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.check.start');
        $this->assertTrue($this->check($made['code'], $maker['headers'])->json('allowed'), 'The code still works: nothing was revoked.');
    }

    /**
     * Make a printed code for a person through the operation, as an admin.
     *
     * @param  Person  $person  Whose it is.
     * @param  array<string, string>  $as  The admin's headers.
     * @return array{id: string, code: string} The code's id and its text, shown this once.
     */
    private function makeCode(Person $person, array $as): array
    {
        $response = $this->callOperation('POST', $this->codesPath($person), ['label' => 'Sample tag'], $as);
        $response->assertStatus(201);

        return ['id' => (string) $response->json('printedCode.id'), 'code' => (string) $response->json('code')];
    }

    /**
     * The path of a person's printed codes.
     *
     * @param  Person  $person  The person.
     */
    private function codesPath(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id.'/printedCodes';
    }
}
