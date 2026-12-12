<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\SuspensionRepository;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\NoShows\NoShowAppeal;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\SignIn\SinglePurposeLink;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\ActedBy;
use App\Support\NoShows\NoShowSettings;
use App\Support\Refusal;
use App\Support\SignIn\SinglePurposeLinkSettings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;
use Tests\Support\TableText;

/**
 * The link that appeals a no-show (docs/design.md EVT-22, SEC-32, API-19): the full set for a link's
 * token. The person's notice carries it; its token reads that one registration and its no-show without
 * the step, and appeals it once, which spends it. A wrong or guessed secret is refused as one; a link
 * spent, run out by the last day to appeal or by its lifetime, another registration's, or one whose
 * person was suspended appeals nothing; one whose person was merged away appeals for the person kept, as
 * every link does. The secret is kept as a fingerprint alone, and is
 * in no log line, no table, no job and no audit entry.
 *
 * Its longer tests take seconds, so they are in the group slow, which the default run leaves out and a
 * landing runs: `mh test phpunit integration --group slow`.
 */
final class NoShowAppealLinkTest extends NoShowAppealsTestCase
{
    public function test_the_notices_link_reads_its_no_show_without_the_step_and_appeals_it_once_which_spends_it(): void
    {
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        [$person, $missed] = $this->missedOne();
        $secret = $this->secretFromNotice($missed);
        $token = $this->exchanged($secret);

        $read = $this->callOperation('GET', '/api/v1/eventRegistrations/'.$missed->public_id, headers: $token)->assertStatus(200)->assertJsonPath('id', $missed->public_id);
        $read->assertJsonMissingPath('noShow.step')->assertJsonMissingPath('noShow.counts')->assertJsonPath('noShow.appeal', null)->assertJsonPath('registeredBy', null);
        $this->assertIsString($read->json('noShow.appealUntil'), 'The page tells the last day to appeal.');
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $token)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/eventRegistrations', headers: $token)->assertStatus(403);

        $this->appeal($missed, $token)->assertStatus(201)->assertJsonPath('status', 'pending')->assertJsonMissingPath('block');
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$missed->public_id, headers: $token)->assertStatus(401);
        $this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(401);
        $this->assertSame(1, $this->stored(NoShowAppeal::class)->where('event_registration_id', $missed->id)->count());

        $link = (new SinglePurposeLink)->newQuery()->where('fingerprint', SinglePurposeLinkService::fingerprint($secret))->sole();
        $this->assertSame([SinglePurposeLinkType::NoShowAppeal, $person->id, $missed->public_id], [$link->type, $link->person_id, $link->subject]);
        $this->assertStringNotContainsString($secret, (string) json_encode($log->entries(), JSON_PARTIAL_OUTPUT_ON_ERROR), 'No log line holds the secret.');
        $this->assertFalse(TableText::anyHolds(['single_purpose_links', 'sign_in_sessions', 'audit_entries', 'audit_sensitive_values', 'jobs', 'hook_outbox', 'idempotency_keys'], $secret), 'No table holds the secret.');
    }

    #[Group('slow')]
    public function test_a_wrong_or_guessed_secret_and_a_link_of_another_registration_appeal_nothing(): void
    {
        [, $missed] = $this->missedOne();
        [, $other] = $this->missedOne();
        $secret = $this->issued($missed);

        $this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => $secret.'x'])->assertStatus(401);
        $this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => str_repeat('A', strlen($secret))])->assertStatus(401);
        $token = $this->exchanged($secret);
        $this->appeal($other, $token)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$other->public_id, headers: $token)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertFalse($this->stored(NoShowAppeal::class)->where('event_registration_id', $other->id)->exists());
        $this->appeal($missed, $token)->assertStatus(201);
    }

    public function test_a_link_stops_at_the_last_day_to_appeal_and_at_the_end_of_its_lifetime(): void
    {
        [, $missed] = $this->missedOne();
        $secret = $this->issued($missed);
        $submitted = $this->classOf($missed)->attendance_submitted_at;
        $this->assertNotNull($submitted);
        $this->travelTo($submitted->addDays(NoShowSettings::DEFAULT_APPEAL_DAYS + 2));
        $this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(401);

        $this->settings->set(SinglePurposeLinkSettings::lifetime(SinglePurposeLinkType::NoShowAppeal), 3_600);
        [, $fresh] = $this->missedOne();
        $short = $this->issued($fresh);
        $token = $this->exchanged($short);
        $this->travel(2)->hours();
        $this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => $short])->assertStatus(401);
        $this->appeal($fresh, $token)->assertStatus(401);
        $this->assertFalse($this->stored(NoShowAppeal::class)->whereIn('event_registration_id', [$missed->id, $fresh->id])->exists());
    }

    #[Group('slow')]
    public function test_a_link_of_a_person_suspended_appeals_nothing_and_one_of_a_person_merged_away_appeals_for_the_person_kept(): void
    {
        [$person, $missed] = $this->missedOne();
        $token = $this->exchanged($this->issued($missed));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($person, 'A test.', ActedBy::person($this->people->person())));
        $this->appeal($missed, $token)->assertStatus(401);

        [$merged, $other] = $this->missedOne();
        $secret = $this->issued($other);
        $token = $this->exchanged($secret);
        $kept = $this->people->person();
        DB::transaction(function () use ($kept, $merged): void {
            $stored = $this->stored(Person::class)->whereKey($kept->id)->sole();
            $stored->fill(['date_of_birth' => $this->stored(Person::class)->whereKey($merged->id)->sole()->date_of_birth]);
            $stored->save();
        });
        $made = $this->app->make(PersonMerger::class)->merge($kept, $merged, $merged);
        $this->assertInstanceOf(Person::class, $made, $made instanceof Refusal ? $made->devMessage : '');
        $this->assertFalse($this->stored(NoShowAppeal::class)->where('event_registration_id', $missed->id)->exists(), 'A suspended person appeals nothing.');
        $this->appeal($other, $token)->assertStatus(201);
        $this->assertSame($kept->id, $this->stored(Registration::class)->whereKey($this->appealOf($other)->event_registration_id)->sole()->person_id, 'The link works on for the person kept, whose no-show it now is.');
    }
}
