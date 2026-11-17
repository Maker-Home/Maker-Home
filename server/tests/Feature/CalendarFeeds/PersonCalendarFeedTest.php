<?php

declare(strict_types=1);

namespace Tests\Feature\CalendarFeeds;

use App\Contracts\People\PersonMerger;
use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use App\Models\CalendarFeeds\CalendarFeed;
use App\Models\People\Person;
use App\Services\CalendarFeeds\CalendarFeedCallers;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\CalendarFeeds\RecordingRefusedCredentials;

/**
 * A person's private calendar feed (docs/design.md EVT-14, API-23, EVT-26, SEC-10, SEC-12, PRM-14): the
 * person makes the secret address of their own feed behind a recent reauthentication, and is shown it once;
 * a calendar program reads it with no credential but the secret, and is given the events the person holds
 * a registration for that is not canceled, events for members included, by their titles, times and status
 * alone, with no place and no link; a new address stops the one before; a wrong or replaced secret, and a
 * secret sent for another person, are answered as a person who does not exist and counted against the
 * caller's address; and nobody else, no key and no personal token makes a person's address.
 */
final class PersonCalendarFeedTest extends CalendarFeedsTestCase
{
    public function test_a_member_makes_their_address_once_and_their_calendar_reads_what_they_are_registered_for_by_titles_times_and_status(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $registered = $this->membersClass(price: 0, days: 4);
        $canceled = $this->membersClass(price: 0, days: 5);
        $notTheirs = $this->membersClass(price: 0, days: 6);
        $this->registrations->registered($registered, $member);
        $this->registrations->canceled($this->registrations->registered($canceled, $member)->registrations[0], $member);
        $this->registrations->registered($notTheirs, $this->member());

        $made = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/calendarFeedAddresses', headers: $as)->assertStatus(201);

        $this->assertSame(['address', 'createdAt'], array_keys((array) $made->json()));
        $this->assertSame('no-store', $made->headers->get('Cache-Control'));
        $address = (string) $made->json('address');
        $this->assertMatchesRegularExpression('#^'.preg_quote(rtrim((string) config('app.url'), '/'), '#').'/api/v1/people/'.$member->public_id.'/calendarFeed\?secret=mhf_[0-9A-Za-z]{43}$#', $address);
        $feed = $this->stored(CalendarFeed::class)->where('person_id', $member->id)->sole();
        $this->assertSame(CarbonImmutable::instance($feed->created_at)->utc()->format('Y-m-d\TH:i:s\Z'), substr((string) $made->json('createdAt'), 0, 19).'Z');

        $read = $this->callOperation('GET', (string) parse_url($address, PHP_URL_PATH).'?'.parse_url($address, PHP_URL_QUERY))->assertStatus(200);

        $this->assertSame('text/calendar; charset=utf-8', $read->headers->get('Content-Type'));
        $this->assertSame('no-store', $read->headers->get('Cache-Control'), 'Nothing along the way keeps a person\'s feed.');
        $file = (string) $read->getContent();
        $this->assertStringContainsString("\r\nNAME:Organization name: my events\r\n", $file);
        $entries = self::entriesOf($file);
        $this->assertCount(1, $entries);
        $this->assertSame(['UID', 'DTSTAMP', 'DTSTART', 'DTEND', 'SUMMARY', 'STATUS'], array_keys($entries[0]), 'Titles, times and status alone: no place and no link.');
        $this->assertSame([$registered->public_id.'-1', 'CONFIRMED', CarbonImmutable::instance($this->at(4))->format('Ymd\THis\Z')], [$entries[0]['UID'], $entries[0]['STATUS'], $entries[0]['DTSTART']]);
        $this->assertStringNotContainsString('LOCATION', $file);
        $this->assertStringNotContainsString('URL:', $file);
    }

    public function test_a_private_event_and_a_draft_are_in_no_feed_and_an_event_for_members_is_in_its_registered_persons(): void
    {
        $member = $this->member();
        $room = $this->ground->room();
        $social = $this->events->event('Sample members evening', [$this->category], EventFixture::room($room), $this->at(3), ['audience' => EventAudience::Members, 'registration' => EventRegistration::Here, 'seats' => 5, 'prices.member' => $this->money(0)]);
        $this->registrations->registered($social, $member);
        $private = $this->events->privateBooking($room, $this->category, $this->at(9));
        $this->assertTrue($private->private);
        $path = $this->addressOf($member)['path'];

        $entries = self::entriesOf((string) $this->callOperation('GET', $path)->assertStatus(200)->getContent());

        $this->assertSame([$social->public_id.'-1'], array_column($entries, 'UID'));
        $this->assertSame('Sample members evening', $entries[0]['SUMMARY']);
    }

    public function test_a_new_address_stops_the_one_before_and_a_wrong_secret_or_another_persons_is_not_found_and_counted(): void
    {
        $refused = new RecordingRefusedCredentials;
        $this->app->instance(RefusedCredentialLimit::class, $refused);
        $this->app->forgetInstance(CalendarFeedCallers::class);
        $member = $this->member();
        $other = $this->member();
        $first = $this->addressOf($member);
        $second = $this->addressOf($member);
        $this->addressOf($other);
        $secret = substr($second['path'], (int) strpos($second['path'], 'secret=') + 7);

        $this->callOperation('GET', $first['path'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', $second['path'])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/calendarFeed?secret='.$secret)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/people/'.$this->member()->public_id.'/calendarFeed?secret='.$secret)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertCount(3, $refused->refused, 'Each wrong secret is counted against the caller\'s address.');
        $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/calendarFeed?secret='.$secret)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/calendarFeed')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['secret']]]);
        $this->callOperation('GET', $second['path'].'&categoryId='.$this->category->id)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['categoryId']]]);
        $refused->over = true;
        $this->callOperation('GET', $first['path'])->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame(1, $this->stored(CalendarFeed::class)->where('person_id', $member->id)->count(), 'A person has one feed.');
    }

    public function test_nobody_else_no_key_and_no_personal_token_makes_a_persons_address_and_a_recent_reauthentication_is_asked(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        [, $admin] = $this->signedIn([Permission::EventsEventManage, Permission::EventsEventViewAll, Permission::EventsRegistrationManage]);
        [, $personal] = $this->signedIn(scope: TokenScope::PersonalToken, person: $member);
        $path = '/api/v1/people/'.$member->public_id.'/calendarFeedAddresses';

        $this->callOperation('POST', $path, headers: $admin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('POST', '/api/v1/people/'.$this->member()->public_id.'/calendarFeedAddresses', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('POST', '/api/v1/people/'.$this->unknownId()->value.'/calendarFeedAddresses', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('POST', $path, headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('POST', $path, headers: $this->eventsKey())->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', $path)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('POST', $path, ['name' => 'Sample'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $this->reauthentications->given = false;
        $this->callOperation('POST', $path, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame('makeCalendarFeedAddress', end($this->reauthentications->asked)[1] ?? null, 'The reauthentication was asked of this operation.');
        $this->assertSame(0, $this->stored(CalendarFeed::class)->where('person_id', $member->id)->count());
        $this->reauthentications->given = true;
        $this->callOperation('POST', $path, headers: $as)->assertStatus(201);
    }

    public function test_a_merge_deletes_the_merged_persons_feed_so_its_address_stops_and_the_person_kept_keeps_theirs(): void
    {
        $kept = $this->people->withSignIn();
        $merged = $this->people->withSignIn();
        $keptPath = $this->addressOf($kept)['path'];
        $mergedFeed = $this->addressOf($merged);
        $feedId = $this->stored(CalendarFeed::class)->where('person_id', $merged->id)->sole()->public_id;

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $kept));

        $this->assertSame(0, $this->stored(CalendarFeed::class)->where('person_id', $merged->id)->count());
        $this->assertSame('deleted', DB::table('audit_entries')->where('record_type', 'calendarFeed')->where('record_public_id', $feedId)->orderByDesc('id')->value('action'));
        $this->callOperation('GET', $mergedFeed['path'])->assertStatus(404);
        $this->callOperation('GET', $keptPath)->assertStatus(200);
    }

    /**
     * The header of an integration key that holds a permission of the events part.
     *
     * @return array<string, string>
     */
    private function eventsKey(): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyManage, Permission::EventsEventViewAll]);
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => [Permission::EventsEventViewAll->value],
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }
}
