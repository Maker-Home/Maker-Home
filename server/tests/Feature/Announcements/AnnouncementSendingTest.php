<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Enums\MailingLists\MailingListCharge;
use App\Enums\MailingLists\MailingListType;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\People\Person;
use App\Services\Broadcasts\BroadcastBook;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\Integrations\TestPluginFolders;

/**
 * Posting an announcement sends it once (docs/design.md MSG-12, MSG-4, MSG-8, MSG-9): a repeated key answers
 * the first and makes nothing more; nothing but the homes and the website makes no broadcast; a tick other
 * than the website makes one broadcast, ordered now, to the computed list of the members in good standing, by
 * the broadcasts part's own send, which reaches by text only those who agreed; a place that fails does not stop
 * the others and is not sent again; and a post refused leaves nothing behind.
 */
final class AnnouncementSendingTest extends AnnouncementsTestCase
{
    public function test_a_repeated_key_answers_the_first_announcement_and_makes_one_broadcast(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $key = 'announcement-'.$this->unknownId()->value;
        $body = ['title' => 'Notice '.$this->unknownId()->value, 'body' => 'Open late.', 'endsAt' => $this->moment($this->now()->addDay()), 'websiteVisibility' => 'everyone', 'channels' => ['email']];
        $broadcasts = DB::table('broadcasts')->count();

        $this->callOperation('POST', '/api/v1/announcements', $body, $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $first = $this->announce($as, $body, $key)->assertStatus(201);
        $second = $this->announce($as, $body, $key)->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(1, DB::table('announcements')->where('title', $body['title'])->count());
        $this->assertSame($broadcasts + 1, DB::table('broadcasts')->count(), 'One broadcast, made once.');
        $broadcast = $this->broadcastOf((string) $first->json('id'));
        $this->assertSame($broadcast->public_id, $first->json('broadcastId'));
        $this->assertSame([$body['title'], $body['title'], 'Open late.', $body['title']."\n\nOpen late."], [$broadcast->name, $broadcast->subject, $broadcast->body, $broadcast->short_body]);
        $this->assertNotNull($broadcast->send_at, 'Its send is ordered now.');
    }

    public function test_an_announcement_for_the_homes_and_the_website_alone_makes_no_broadcast_and_sends_nothing(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $broadcasts = DB::table('broadcasts')->count();

        $posted = $this->announce($as, ['websiteVisibility' => 'everyone'])->assertStatus(201)->assertJsonPath('broadcastId', null);

        $this->assertNull($this->announcement((string) $posted->json('id'))->broadcast_id);
        $this->assertSame($broadcasts, DB::table('broadcasts')->count());
        $this->assertSame(0, $this->outbox->attempts);
    }

    public function test_email_goes_to_the_members_in_good_standing_and_text_only_to_those_who_agreed_through_the_broadcast(): void
    {
        [$member, $address] = $this->knownMember();
        $agreed = $this->textable($member);
        [$other] = $this->knownMember();
        $notAgreed = $this->textable($other, false);
        $lapsed = $this->stored(Person::class)->whereKey($this->fixture->lapsed()->person_id)->firstOrFail();
        $lapsedAddress = $this->knownAddress($lapsed);
        $nonmember = $this->people->person();
        $nonmemberAddress = $this->knownAddress($nonmember);
        [, $as] = $this->signedIn(self::ADMIN);

        $posted = $this->announce($as, ['channels' => ['email', 'text']])->assertStatus(201);
        $broadcast = $this->broadcastOf((string) $posted->json('id'));
        $lists = $this->app->make(BroadcastBook::class)->listsOf($broadcast);
        $this->tick();

        $this->assertCount(1, $lists, 'The broadcast goes to one list.');
        $this->assertSame([MailingListType::Computed, PeopleSetKey::GoodStanding, MailingListCharge::System], [$lists[0]->type, $lists[0]->people_set, $lists[0]->in_charge]);
        $recipients = DB::table('broadcast_recipients')->where('broadcast_id', $broadcast->id);
        $this->assertTrue((clone $recipients)->where('channel', 'email')->where('destination', $address)->exists(), 'A member in good standing is emailed.');
        $this->assertFalse((clone $recipients)->whereIn('destination', [$lapsedAddress, $nonmemberAddress])->exists(), 'Nobody who is not in good standing is sent anything.');
        $this->assertTrue((clone $recipients)->where('channel', 'text')->where('destination', $agreed)->exists(), 'A member who agreed to texts is texted.');
        $this->assertFalse((clone $recipients)->where('destination', $notAgreed)->exists(), 'A member who did not agree is not texted.');
        // An email alone carries a body longer than a text could.
        $second = $this->announce($as, ['channels' => ['email'], 'body' => str_repeat('a', 1600)])->assertStatus(201);
        $this->assertSame($lists[0]->id, $this->app->make(BroadcastBook::class)->listsOf($this->broadcastOf((string) $second->json('id')))[0]->id, 'The list is made once and found again.');
    }

    public function test_a_place_that_fails_does_not_stop_the_others_reads_failed_and_is_not_sent_again(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $this->listing('sample-news', 'sample-broken', 'sample-other');
        $this->outbox->refused = ['sample-broken'];

        $posted = $this->announce($as, ['sharedPlaces' => [$this->placeAt('sample-news'), $this->placeAt('sample-broken'), $this->placeAt('sample-other')]])->assertStatus(201);
        $broadcast = $this->broadcastOf((string) $posted->json('id'));
        $this->tick();
        $this->work($broadcast, true);
        $this->work($broadcast, true);
        $this->tick();

        $this->assertSame([['chat', 'sample-news'], ['chat', 'sample-other']], $this->carried(), 'Each place that takes it is posted to once.');
        $read = $this->callOperation('GET', '/api/v1/broadcasts/'.$broadcast->public_id, headers: $as)->assertStatus(200);
        $this->assertSame(['sample-news' => 'sent', 'sample-broken' => 'failed', 'sample-other' => 'sent'], ApiTestCase::withoutTags(array_column((array) $read->json('sharedPlaces'), 'state', 'place')));
        $this->assertSame(['sample-news' => 'Name of sample-news', 'sample-broken' => 'Name of sample-broken', 'sample-other' => 'Name of sample-other'], ApiTestCase::withoutTags(array_column((array) $read->json('sharedPlaces'), 'name', 'place')), 'Each place answers the name its transport listed.');
    }

    public function test_a_post_refused_leaves_no_announcement_broadcast_list_or_audit_entry(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        // The test's only transport posts and carries no email, so an email is refused for want of one.
        $this->folders = new TestPluginFolders;
        $this->transport = $this->placeTransport(['carriesChat', 'toSharedPlace']);
        $this->listing('sample-news');
        $counted = fn (): array => array_map(static fn (string $table): int => DB::table($table)->count(), ['announcements', 'broadcasts', 'mailing_lists', 'audit_entries']);
        $before = $counted();
        $this->settings->set(SystemSettings::ORGANIZATION_POSTAL_ADDRESS, '');

        $this->announce($as, ['channels' => ['email']])->assertStatus(422)->assertJsonPath('error.code', 'settingsNeeded');
        $this->settings->set(SystemSettings::ORGANIZATION_POSTAL_ADDRESS, self::POSTAL);
        $this->announce($as, ['sharedPlaces' => [$this->placeAt('sample-unlisted')]])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['sharedPlaces.0.place']]]);
        $this->announce($as, ['sharedPlaces' => [['pluginId' => $this->unknownId()->value, 'place' => 'sample-news']]])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->announce($as, ['channels' => ['text'], 'body' => str_repeat('a', 1600)])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['body']]]);
        $this->announce($as, ['channels' => ['chatChannel']])->assertStatus(400);
        $this->outbox->postPlacesThrow = true;
        $this->announce($as, ['sharedPlaces' => [$this->placeAt('sample-news')]])->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->outbox->postPlacesThrow = false;
        $this->announce($as, ['channels' => ['email']])->assertStatus(422)->assertJsonPath('error.code', 'noWorkingChannel');

        $this->assertSame($before, $counted(), 'No announcement, broadcast, list or audit entry is left.');
    }

    public function test_a_broadcast_answers_the_announcement_that_holds_it_and_one_of_its_own_answers_none(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $id = (string) $this->announce($as, ['channels' => ['email']])->assertStatus(201)->json('id');
        $broadcast = $this->broadcastOf($id);
        $own = $this->callOperation('POST', '/api/v1/broadcasts', ['name' => 'A broadcast of its own'], [...$as, 'Idempotency-Key' => 'broadcast-'.$this->unknownId()->value])->assertStatus(201);

        $this->callOperation('GET', '/api/v1/broadcasts/'.$broadcast->public_id, headers: $as)->assertStatus(200)->assertJsonPath('announcementId', $id);
        $this->callOperation('GET', '/api/v1/broadcasts/'.$own->json('id'), headers: $as)->assertStatus(200)->assertJsonPath('announcementId', null);
    }
}
