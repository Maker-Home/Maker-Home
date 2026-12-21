<?php

declare(strict_types=1);

namespace Tests\Feature\DirectorySyncs;

use App\Contracts\Certifications\CertificationRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Jobs\DirectorySyncs\SendDirectorySyncNotice;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\DirectorySyncs\DirectorySync;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\DirectorySyncs\DirectorySyncs;
use App\Services\Programs\Programs;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationDetails;
use App\Support\DirectorySyncs\DirectorySyncNotices;
use App\Support\DirectorySyncs\DirectorySyncWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakeMessageTransportPlugin;
use Tests\Support\Sessions\SetUpForSessions;

/**
 * A directory sync that follows the holders of a certification keeps to the holdings that count, current
 * or due for renewal (docs/design.md SLK-4, CERT-6): an expired holder, who still reads the certification's
 * documents (CNT-7), is not added to it. A program's channel that follows the holders of the certification the
 * program grants (SLK-12) adds a holder, and removes and tells one whose holding no longer counts.
 */
final class CertificationHoldersDirectorySyncTest extends DirectorySyncsTestCase
{
    public function test_an_expired_holder_is_not_added_to_a_channel_for_the_certification_s_holders(): void
    {
        $now = CarbonImmutable::now()->setTime(12, 0);
        $this->travelTo($now);
        $certification = $this->actors->actingAs(FakeActorContext::person(), fn (): Certification => DB::transaction(fn (): Certification => $this->app->make(Certifications::class)->create(
            new CertificationDetails('Certification '.bin2hex(random_bytes(4)), '', null, 30, 5, 10, [RenewalMethod::Grant], null, null),
        )));
        $current = $this->people->person();
        $expired = $this->people->person();
        $this->travelTo($now->subDays(33));
        $this->grant($expired, $certification);
        $this->travelTo($now);
        $this->grant($current, $certification);
        $chat = $this->keeper();
        $currentAccount = $this->tieChat($current, $chat);
        $this->tieChat($expired, $chat);
        $channelId = $this->channelId();
        $channel = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(DirectorySyncs::class)->create(
            new DirectorySyncWriting($chat->id->value, new PeopleSetChoice(PeopleSetKey::CertificationHolders, $certification->public_id), $channelId, null, false),
        )));
        $this->assertInstanceOf(DirectorySync::class, $channel);

        $this->assertTrue($this->syncOnce($channel));

        $expected = [FakeMessageTransportPlugin::OWN_ACCOUNT, $currentAccount];
        sort($expected);
        $this->assertSame($expected, $this->membersOf($channelId), 'The current holder is added, and the expired one is not.');
    }

    public function test_a_program_s_channel_that_follows_its_certification_s_holders_removes_and_tells_a_holder_whose_holding_was_revoked(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView, Permission::MessagesDirectorySyncCreate]);
        $ground = $this->app->make(SetUpForSessions::class);
        $sessions = $this->app->make(SessionFixture::class);
        $program = $this->app->make(Programs::class)->record($ground->twoPriceProgram($sessions->money(0), $sessions->money(0), $sessions->money(0))->id);
        $this->assertInstanceOf(Program::class, $program);
        $certification = $this->actors->actingAs(FakeActorContext::person(), fn (): Certification => DB::transaction(fn (): Certification => $this->app->make(Certifications::class)->create(
            new CertificationDetails('Certification '.bin2hex(random_bytes(4)), '', null, 30, 5, 10, [RenewalMethod::Grant], $program, null),
        )));
        $kept = $this->people->person();
        $revoked = $this->people->person();
        $this->grant($kept, $certification);
        $this->grant($revoked, $certification);
        $chat = $this->keeper();
        $keptAccount = $this->tieChat($kept, $chat);
        $this->tieChat($revoked, $chat);
        $channelId = $this->channelId();
        $this->callOperation('POST', '/api/v1/directorySyncs', ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'certificationHolders', 'recordId' => $certification->public_id], 'channelId' => $channelId], [...$as, 'Idempotency-Key' => 'channel-'.self::idempotencyKey()])
            ->assertStatus(201)->assertJsonPath('peopleSet.set', 'certificationHolders')->assertJsonPath('removesPeople', true);
        $channel = (new DirectorySync)->newQuery()->where('channel_reference', $channelId)->sole();
        $this->assertInstanceOf(DirectorySync::class, $channel);
        $this->assertTrue($this->syncOnce($channel));
        $holding = (new CertificationHolding)->newQuery()->where('person_id', $revoked->id)->where('certification_id', $certification->id)->sole();
        $this->assertInstanceOf(CertificationHolding::class, $holding);
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(CertificationHoldings::class)->revoke($holding, ActedBy::system(), 'Left the guard off.')));

        $this->assertTrue($this->syncOnce($channel));

        $expected = [FakeMessageTransportPlugin::OWN_ACCOUNT, $keptAccount];
        sort($expected);
        $this->assertSame($expected, $this->membersOf($channelId), 'The holder stays, and the one revoked is removed.');
        $told = array_map(static fn (SendDirectorySyncNotice $job): array => [$job->key, $job->personId], array_values(array_filter(Bus::dispatched(SendDirectorySyncNotice::class)->all(), static fn (mixed $job): bool => $job instanceof SendDirectorySyncNotice && $job->key === DirectorySyncNotices::REMOVED)));
        $this->assertSame([[DirectorySyncNotices::REMOVED, $revoked->public_id]], $told, 'The person removed is told.');
    }

    /**
     * Grant a person a certification by hand, now, as the certifications part grants it to another part.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    private function grant(Person $person, Certification $certification): void
    {
        $grants = $this->app->make(CertificationRepository::class);
        $this->assertTrue($this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $grants->grant(null, $person, $grants->findForUpdate($certification->id) ?? $certification))));
    }
}
