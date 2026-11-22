<?php

declare(strict_types=1);

namespace Tests\Feature\Directory;

use App\Contracts\Hooks\OutboundHttp;
use App\Contracts\People\GravatarLookup;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Jobs\People\LookUpGravatars;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\People\PersonGravatar;
use App\Services\People\OutboundGravatarLookup;
use App\Services\People\PersonGravatars;
use App\Support\Database\RuntimeEnvironment;
use App\Support\People\DetailsChange;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\Hooks\FakeOutboundHttp;
use Tests\Support\MemoryLogger;
use Tests\Support\People\FakeGravatarLookup;
use Tests\Support\TableText;

/**
 * A person's Gravatar as their picture (docs/design.md MEM-13, SEC-65): looked up by a scheduled run, by the
 * hash of their address alone, for whoever may be asked, of any age; kept, or the answer that there is none,
 * and not asked again inside seven days; given by every read of the photo where the person gave none; ended
 * at once by the person's switch or the setting, and removed by the next run; removed by a merge; and
 * told by the read of who is calling as the person's own read tells it. The lookup over the call out asks the documented address, and a development site looks up over it as any
 * site does, while every application a test makes looks up through the tests' fake.
 */
final class PersonGravatarTest extends DirectoryTestCase
{
    private FakeGravatarLookup $lookup;

    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->lookup = new FakeGravatarLookup;
        $this->app->instance(GravatarLookup::class, $this->lookup);
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        $this->app->forgetInstance(PersonGravatars::class);
    }

    public function test_a_due_person_is_asked_once_by_the_hash_alone_and_every_read_gives_the_picture(): void
    {
        [$person, $as] = $this->subject();
        $address = $this->addressOf($person);
        $hash = hash('sha256', strtolower(trim($address)));
        $picture = self::png(8, 8).random_bytes(600);
        $this->lookup->serve($hash, $picture);

        $this->runJob();

        $this->assertSame(1, $this->lookup->timesAsked($hash));
        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200);
        $this->assertSame([true, 'gravatar', true], [$read->json('hasPhoto'), $read->json('photoSource'), $read->json('useGravatar')]);
        $this->assertNotNull($read->json('photoKeptAt'));
        $this->assertSame($picture, $this->callOperation('GET', $this->personPath($person, 'photo'), headers: $as)->assertStatus(200)->streamedContent());
        $file = $this->stored(StoredFile::class)->where('purpose', PersonGravatars::PURPOSE)->where('owner_id', $this->rowOf($person)->id)->sole();
        $this->assertNotNull($file->encrypted_key, 'The picture is kept encrypted, as a photo is.');

        $logged = (string) json_encode($this->log->entries());
        foreach ([$address, $hash, $person->public_id, $person->display_name] as $secret) {
            $this->assertStringNotContainsString($secret, $logged, 'The log names nobody and holds no address.');
        }
        $this->assertFalse(TableText::anyHolds(['audit_entries', 'jobs', 'log_entries', 'hook_outbox', 'person_gravatars'], $address), 'No table but the contact point holds the address.');
        $this->assertFalse(TableText::anyHolds(['audit_entries', 'audit_sensitive_values', 'jobs', 'log_entries', 'hook_outbox'], $hash), 'The trail and the jobs do not hold even the hash.');
    }

    public function test_no_picture_is_kept_as_such_and_not_asked_again_inside_seven_days(): void
    {
        [$person, $as] = $this->subject();
        [$other] = $this->subject();
        $hash = $this->hashOf($person);
        $this->lookup->serve($this->hashOf($other), 'Not a picture at all.');

        $this->runJob();
        $this->runJob();

        $this->assertSame([1, 1], [$this->lookup->timesAsked($hash), $this->lookup->timesAsked($this->hashOf($other))]);
        $this->assertSame([null, null], [$this->rowOf($person)->picture_sha256, $this->rowOf($other)->picture_sha256], 'None, and bytes that fail the photo\'s checks, are kept as no picture.');
        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200);
        $this->assertSame([false, null], [$read->json('hasPhoto'), $read->json('photoSource')]);
        $this->callOperation('GET', $this->personPath($person, 'photo'), headers: $as)->assertStatus(404);
    }

    public function test_nobody_who_may_not_be_asked_is_asked_and_a_person_of_any_age_is(): void
    {
        [$switchedOff, $as] = $this->subject();
        $this->callOperation('PATCH', '/api/v1/people/'.$switchedOff->public_id, ['useGravatar' => false], $this->withTagOf('/api/v1/people/'.$switchedOff->public_id, $as))
            ->assertStatus(200)->assertJsonPath('useGravatar', false);
        $unconfirmed = $this->people->person();
        [$merged] = $this->subject();
        [$kept] = $this->subject();
        $mergedHash = $this->hashOf($merged);
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));
        [$uploaded] = $this->subject();
        $this->photo($uploaded);
        $young = $this->confirmed($this->people->bornYearsAgo(12));
        $noBirthday = $this->confirmed(null);

        $this->runJob();

        foreach (['switched off' => $this->hashOf($switchedOff), 'unconfirmed' => $this->hashOf($unconfirmed), 'merged' => $mergedHash, 'uploaded' => $this->hashOf($uploaded)] as $reason => $hash) {
            $this->assertSame(0, $this->lookup->timesAsked($hash), "A person {$reason} is not asked.");
        }
        $this->assertSame([1, 1], [$this->lookup->timesAsked($this->hashOf($young)), $this->lookup->timesAsked($this->hashOf($noBirthday))], 'Age decides nothing.');

        [$late] = $this->subject();
        $this->settings->set(PersonGravatars::ENABLED_SETTING, false);
        $this->runJob();
        $this->assertSame(0, $this->lookup->timesAsked($this->hashOf($late)), 'Nobody is asked while the setting is off.');
    }

    public function test_the_switch_and_the_setting_stop_the_picture_at_once_and_the_next_run_removes_it(): void
    {
        [$person, $as] = $this->subject();
        [$other, $otherAs] = $this->subject();
        $this->lookup->serve($this->hashOf($person), self::png(4, 4));
        $this->lookup->serve($this->hashOf($other), self::png(5, 5));
        $this->runJob();

        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['useGravatar' => false], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))
            ->assertStatus(200)->assertJsonPath('hasPhoto', false)->assertJsonPath('photoSource', null)->assertJsonPath('useGravatar', false);
        $this->callOperation('GET', $this->personPath($person, 'photo'), headers: $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id, headers: $otherAs)->assertJsonPath('photoSource', 'gravatar');
        $row = $this->rowOf($person);
        $this->runJob();
        $this->assertSame(0, $this->stored(PersonGravatar::class)->where('person_id', $person->id)->count());
        $this->assertSame(0, $this->stored(StoredFile::class)->where('purpose', PersonGravatars::PURPOSE)->where('owner_id', $row->id)->count(), 'Its file went first.');

        $this->settings->set(PersonGravatars::ENABLED_SETTING, false);
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id, headers: $otherAs)->assertJsonPath('hasPhoto', false)->assertJsonPath('photoSource', null);
        $this->callOperation('GET', '/api/v1/organization')->assertJsonPath('gravatarEnabled', false);
        $this->runJob();
        $this->assertSame(0, $this->stored(PersonGravatar::class)->where('person_id', $other->id)->count());
    }

    public function test_a_changed_address_is_asked_again(): void
    {
        [$person] = $this->subject();
        $first = $this->hashOf($person);
        $this->runJob();
        $changed = $this->app->make(PersonRecords::class)->changeDetails($person, new DetailsChange(changesEmail: true, email: 'Changed-'.bin2hex(random_bytes(4)).'@example.org', emailConfirmed: true));
        $this->assertInstanceOf(Person::class, $changed);

        $this->runJob();

        $second = $this->hashOf($person);
        $this->assertNotSame($first, $second);
        $this->assertSame([1, 1], [$this->lookup->timesAsked($first), $this->lookup->timesAsked($second)]);
        $this->assertSame($second, $this->rowOf($person)->address_hash);
    }

    public function test_an_upload_wins_and_its_removal_gives_the_gravatar_back(): void
    {
        [$person, $as] = $this->subject();
        $gravatar = self::png(6, 6).random_bytes(100);
        $this->lookup->serve($this->hashOf($person), $gravatar);
        $this->runJob();
        $upload = self::png(9, 9).random_bytes(100);

        $this->callOperationWithBody('PUT', $this->personPath($person, 'photo'), $upload, 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $as))
            ->assertStatus(200)->assertJsonPath('photoSource', 'upload');
        $this->assertSame($upload, $this->callOperation('GET', $this->personPath($person, 'photo'), headers: $as)->streamedContent());
        $this->runJob();
        $this->callOperation('DELETE', $this->personPath($person, 'photo'), headers: $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertJsonPath('photoSource', 'gravatar');
        $this->assertSame($gravatar, $this->callOperation('GET', $this->personPath($person, 'photo'), headers: $as)->streamedContent());
        $this->callOperation('DELETE', $this->personPath($person, 'photo'), headers: $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(404);
    }

    public function test_a_merge_removes_the_merged_persons_gravatar_and_never_moves_it(): void
    {
        [$kept] = $this->subject();
        [$merged] = $this->subject();
        $this->lookup->serve($this->hashOf($kept), self::png(3, 3));
        $this->lookup->serve($this->hashOf($merged), self::png(7, 7));
        $this->runJob();
        $mergedRow = $this->rowOf($merged);
        $keptRow = $this->rowOf($kept);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame(0, $this->stored(PersonGravatar::class)->whereKey($mergedRow->id)->count());
        $this->assertSame(0, $this->stored(StoredFile::class)->where('purpose', PersonGravatars::PURPOSE)->where('owner_id', $mergedRow->id)->count());
        $this->assertSame($keptRow->picture_sha256, $this->rowOf($kept)->picture_sha256);
    }

    public function test_the_read_of_who_is_calling_says_whether_the_caller_has_a_picture_as_their_own_read_does(): void
    {
        [$uploaded, $uploadedAs] = $this->subject();
        $this->photo($uploaded);
        [$gravatar, $gravatarAs] = $this->subject();
        $this->lookup->serve($this->hashOf($gravatar), self::png(5, 5));
        [$none, $noneAs] = $this->subject();
        $this->runJob();

        foreach ([[$uploaded, $uploadedAs, true], [$gravatar, $gravatarAs, true], [$none, $noneAs, false]] as [$person, $as, $has]) {
            $token = $this->callOperation('GET', '/api/v1/tokens/current', headers: $as)->assertStatus(200);
            $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200);
            $this->assertSame([$has, $read->json('photoKeptAt')], [$token->json('hasPhoto'), $token->json('photoKeptAt')]);
            $this->assertSame($has, $read->json('hasPhoto'));
            $this->assertSame($has, $token->json('photoKeptAt') !== null);
            $this->assertSame('no-store', $token->headers->get('Cache-Control'));
        }
    }

    public function test_the_lookup_asks_the_documented_address_and_any_answer_but_a_picture_or_none_ends_the_run(): void
    {
        $http = new FakeOutboundHttp;
        $lookup = new OutboundGravatarLookup($http);
        [$found, $none, $broken] = [str_repeat('a', 64), str_repeat('b', 64), str_repeat('c', 64)];
        $http->serve('https://gravatar.com/avatar/'.$found.'?s=512&d=404&r=g', 'picture bytes');
        $http->serve('https://gravatar.com/avatar/'.$broken.'?s=512&d=404&r=g', 'Busy', 503);

        $this->assertSame(['picture bytes', null], [$lookup->picture($found), $lookup->picture($none)]);
        $this->assertInstanceOf(Refusal::class, $lookup->picture($broken));
        $this->assertSame(array_map(static fn (string $hash): string => 'https://gravatar.com/avatar/'.$hash.'?s=512&d=404&r=g', [$found, $none, $broken]), $http->fetched);

        [$first] = $this->subject();
        [$second] = $this->subject();
        $this->lookup->failing = true;
        $this->runJob();
        $this->assertSame(1, count($this->lookup->asked), 'The first answer that is neither ends the run.');
        $this->assertSame(0, $this->stored(PersonGravatar::class)->whereIn('person_id', [$first->id, $second->id])->count(), 'It writes nothing.');
    }

    public function test_a_development_site_looks_up_over_the_call_out(): void
    {
        /** @var Application $site The application as the site boots it, without the tests' fake. */
        $site = require base_path('bootstrap/app.php');
        $site->make(Kernel::class)->bootstrap();
        $site->instance(OutboundHttp::class, new FakeOutboundHttp);

        $this->assertTrue($site->make(RuntimeEnvironment::class)->isDevelopment());
        $this->assertInstanceOf(OutboundGravatarLookup::class, $site->make(GravatarLookup::class));
    }

    public function test_every_application_a_test_makes_looks_up_through_the_fake(): void
    {
        $this->assertInstanceOf(FakeGravatarLookup::class, $this->createApplication()->make(GravatarLookup::class), 'No test reaches the service.');
    }

    /**
     * Run the job, as the schedule does.
     */
    private function runJob(): void
    {
        $this->app->call([new LookUpGravatars, 'handle']);
    }

    /**
     * The address a person's messages go to.
     *
     * @param  Person  $person  The person.
     */
    private function addressOf(Person $person): string
    {
        return (string) $this->app->make(PersonRecords::class)->email($person)?->value;
    }

    /**
     * The hash the service is asked by for a person: of their address, trimmed and lower-cased.
     *
     * @param  Person  $person  The person.
     */
    private function hashOf(Person $person): string
    {
        return hash('sha256', strtolower(trim($this->addressOf($person))));
    }

    /**
     * A person's lookup.
     *
     * @param  Person  $person  The person.
     */
    private function rowOf(Person $person): PersonGravatar
    {
        return $this->stored(PersonGravatar::class)->where('person_id', $person->id)->sole();
    }

    /**
     * A member in good standing whose address is known to be theirs, as one the import brought is, signed in.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function subject(): array
    {
        $person = $this->confirmed($this->people->bornYearsAgo(34));
        $this->fixture->inGoodStanding(holder: $person);

        return $this->signedIn([], person: $person);
    }

    /**
     * A person whose address is known to be theirs, as one the import brought is.
     *
     * @param  ?\DateTimeImmutable  $bornOn  Their day of birth; null for none on record.
     */
    private function confirmed(?\DateTimeImmutable $bornOn): Person
    {
        $tail = bin2hex(random_bytes(5));

        return $this->app->make(PersonRecords::class)->create(new NewPerson(legalName: "Sample Person {$tail}", dateOfBirth: $bornOn, email: "imported-{$tail}@example.org", emailConfirmed: true));
    }
}
