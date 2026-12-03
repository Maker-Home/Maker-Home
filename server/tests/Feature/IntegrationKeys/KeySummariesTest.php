<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\SignInAddresses;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\SettingsReader;
use App\Enums\People\SignInAddressOutcome;
use App\Jobs\IntegrationKeys\SendKeySummaries;
use App\Models\Notifications\Message;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\IntegrationKeys\KeySummaries;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\PersonFixture;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\IntegrationKeys\NotYetNotifier;
use Tests\Support\StaticSettings;

/**
 * The daily summary of the integration keys made and replaced (docs/design.md SEC-28, R72): each system
 * admin is told, from a decent hour of the organization's day, how many keys were made and given a new
 * secret the day before, each by its short id, with its name beside it for a confirmed address; once a
 * day, and not at all on a day with none. The day and the hour are the organization's, in its own zone; a
 * day not told by its end is told the day after; an admin a run cannot reach is handed it by a later run;
 * and an admin is handed only the days that ended after they held the role.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class KeySummariesTest extends IntegrationKeysTestCase
{
    /** How many tests of the class have started, so each works on a day of its own. */
    private static int $started = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // Far ahead, on a day no other test makes a key on, and more days after the last test's than a run
        // looks back.
        $this->travelTo(CarbonImmutable::now('UTC')->addYears(40)->addDays((KeySummaries::DAYS_CAUGHT_UP + 3) * self::$started++)->startOfDay()->addHours(14));
    }

    #[Group('slow')]
    public function test_the_keys_made_and_given_a_new_secret_are_named_to_each_system_admin_once_the_next_morning(): void
    {
        $admin = $this->admin();
        $this->app->make(SystemAdmins::class)->make($admin['person']);
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $replaced = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $this->callOperation('POST', '/api/v1/integrationKeys/'.$replaced['id'].'/replace', headers: $admin['headers'])->assertStatus(201);
        $shortIds = $this->shortIdsOf([$made['id'], $replaced['id']]);
        $summaries = $this->app->make(KeySummaries::class);

        $this->travelTo(CarbonImmutable::now('UTC')->addDay()->startOfDay()->addHours(KeySummaries::SENT_FROM_HOUR)->subMinute());
        $this->assertSame(0, $summaries->send(), 'Not before a decent hour.');
        $this->travel(1)->minutes();
        $this->runJob();
        $this->runJob();

        $this->assertCount(1, $this->summariesOf($admin['person']->id), 'Once a day, however often it runs.');
        [$madeKeys, $replacedKeys] = $summaries->madeAndReplaced(CarbonImmutable::now('UTC')->subDay()->startOfDay(), CarbonImmutable::now('UTC')->startOfDay());
        $this->assertSame([$shortIds[$made['id']], $shortIds[$replaced['id']]], array_values(array_intersect(array_column($madeKeys, 'shortId'), $shortIds)));
        $this->assertSame([$shortIds[$replaced['id']]], array_column($replacedKeys, 'shortId'), 'Only the key given a new secret is named as replaced.');
    }

    public function test_a_day_with_no_key_made_or_replaced_sends_nothing(): void
    {
        $admin = $this->admin();
        $this->app->make(SystemAdmins::class)->make($admin['person']);
        $this->travelTo(CarbonImmutable::now('UTC')->addDay()->startOfDay()->addHours(KeySummaries::SENT_FROM_HOUR + 1));

        $this->assertSame([[], []], $this->app->make(KeySummaries::class)->madeAndReplaced(CarbonImmutable::now('UTC')->subDay()->startOfDay(), CarbonImmutable::now('UTC')->startOfDay()));
        $this->assertSame(0, $this->app->make(KeySummaries::class)->send());
        $this->assertSame([], $this->summariesOf($admin['person']->id));
    }

    #[Group('slow')]
    public function test_in_a_zone_west_of_utc_a_key_made_late_in_the_evening_is_told_from_nine_the_next_morning_there(): void
    {
        $this->inZone('Pacific/Honolulu');
        $evening = CarbonImmutable::now('Pacific/Honolulu')->startOfDay()->addHours(22)->addMinutes(30);
        $this->travelTo($evening);
        $admin = $this->systemAdmin();
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $shortId = $this->shortIdsOf([$made['id']])[$made['id']];

        $this->travelTo($evening->addDay()->startOfDay()->addHours(KeySummaries::SENT_FROM_HOUR)->subMinute());
        $this->runJob();
        $this->assertSame([], $this->summariesOf($admin['person']->id), 'Not before nine in the organization\'s morning, though it is past nine in UTC.');
        $this->travel(1)->minutes();
        $this->runJob();

        $sent = $this->summariesOf($admin['person']->id);
        $this->assertCount(1, $sent);
        $parameters = json_decode($sent[0]->parameters, true);
        $this->assertIsArray($parameters);
        $this->assertSame($evening->format('Y-m-d'), $parameters['day'], 'The day is the organization\'s, which in UTC was the next.');
        $this->assertContains($shortId, explode(', ', (string) $parameters['made']));
        $this->assertSame(KeySummaries::NONE, $parameters['replaced']);
    }

    #[Group('slow')]
    public function test_a_day_not_told_by_its_end_is_told_the_day_after(): void
    {
        $admin = $this->systemAdmin();
        $day = CarbonImmutable::now('UTC');
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $shortId = $this->shortIdsOf([$made['id']])[$made['id']];

        // The scheduler is down from the key's day until the morning of the day after the next.
        $this->travelTo($day->addDays(2)->startOfDay()->addHours(KeySummaries::SENT_FROM_HOUR + 1));
        $this->runJob();
        $this->runJob();

        $sent = $this->summariesOf($admin['person']->id);
        $this->assertCount(1, $sent);
        $parameters = json_decode($sent[0]->parameters, true);
        $this->assertIsArray($parameters);
        $this->assertSame($day->format('Y-m-d'), $parameters['day']);
        $this->assertContains($shortId, explode(', ', (string) $parameters['made']));
    }

    #[Group('slow')]
    public function test_where_the_clocks_go_forward_at_midnight_a_key_of_the_first_hour_of_the_day_before_is_told(): void
    {
        $zone = new \DateTimeZone('America/Havana');
        $change = null;
        foreach ($zone->getTransitions(CarbonImmutable::now('UTC')->getTimestamp(), CarbonImmutable::now('UTC')->addYears(2)->getTimestamp()) as $transition) {
            if ($transition['isdst'] && CarbonImmutable::createFromTimestamp($transition['ts'], $zone)->format('H:i') === '01:00') {
                $change = CarbonImmutable::createFromTimestamp($transition['ts'], $zone);

                break;
            }
        }
        $this->assertNotNull($change, 'The zone\'s clocks go forward at midnight once a year.');
        $this->inZone($zone->getName());
        $this->travelTo($change->subDay()->setTime(0, 30));
        $admin = $this->systemAdmin();
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $shortId = $this->shortIdsOf([$made['id']])[$made['id']];

        $this->travelTo($change->setTime(KeySummaries::SENT_FROM_HOUR + 1, 0));
        $this->runJob();

        $sent = $this->summariesOf($admin['person']->id);
        $this->assertCount(1, $sent);
        $parameters = json_decode($sent[0]->parameters, true);
        $this->assertIsArray($parameters);
        $this->assertSame($change->subDay()->format('Y-m-d'), $parameters['day']);
        $this->assertContains($shortId, explode(', ', (string) $parameters['made']));
    }

    #[Group('slow')]
    public function test_an_admin_a_run_cannot_reach_is_handed_it_by_a_later_run(): void
    {
        $admin = $this->admin();
        $this->app->make(SystemAdmins::class)->make($admin['person']);
        $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $notifier = new NotYetNotifier($this->app->make(Notifier::class));
        $notifier->notYetFor = [$admin['person']->public_id];
        $this->app->instance(Notifier::class, $notifier);

        $this->travelTo(CarbonImmutable::now('UTC')->addDay()->startOfDay()->addHours(KeySummaries::SENT_FROM_HOUR));
        $this->runJob();
        $this->assertSame([], $this->summariesOf($admin['person']->id));
        $this->travel(1)->hours();
        $this->runJob();

        $this->assertCount(1, $this->summariesOf($admin['person']->id));
    }

    #[Group('slow')]
    public function test_a_new_system_admin_is_handed_only_the_days_that_ended_after_they_held_the_role(): void
    {
        $admin = $this->admin();
        $this->app->make(SystemAdmins::class)->make($admin['person']);
        $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $this->travelTo(CarbonImmutable::now('UTC')->addDays(2)->startOfDay()->addHours(14));
        $newAdmin = $this->admin();
        $this->app->make(SystemAdmins::class)->make($newAdmin['person']);
        $this->makeKey($newAdmin['headers'], ['system.integrationKey.view']);

        $this->travelTo(CarbonImmutable::now('UTC')->addDay()->startOfDay()->addHours(KeySummaries::SENT_FROM_HOUR));
        $this->runJob();

        $this->assertCount(2, $this->summariesOf($admin['person']->id), 'The older admin is told both days that had a key.');
        $this->assertCount(1, $this->summariesOf($newAdmin['person']->id), 'The new admin is told only the day that ended after they held the role.');
    }

    #[Group('slow')]
    public function test_a_key_is_named_by_its_short_id_and_counted_whatever_its_name_says(): void
    {
        $admin = $this->systemAdmin();
        $none = $this->makeKey($admin['headers'], ['system.integrationKey.view'], ['name' => KeySummaries::NONE]);
        $renamed = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $this->callOperation('PATCH', '/api/v1/integrationKeys/'.$renamed['id'], ['name' => 'Another key'], $this->withTagOf('/api/v1/integrationKeys/'.$renamed['id'], $admin['headers']))->assertStatus(200);
        $shortIds = $this->shortIdsOf([$none['id'], $renamed['id']]);

        $this->travelTo(CarbonImmutable::now('UTC')->addDay()->startOfDay()->addHours(KeySummaries::SENT_FROM_HOUR));
        $this->runJob();

        $sent = $this->summariesOf($admin['person']->id);
        $this->assertCount(1, $sent);
        $parameters = json_decode($sent[0]->parameters, true);
        $this->assertIsArray($parameters);
        $made = explode(', ', (string) $parameters['made']);
        $this->assertContains($shortIds[$none['id']], $made, 'A key named none is listed as made, by its short id.');
        $this->assertContains($shortIds[$renamed['id']], $made, 'A key renamed is listed by the short id it had when it was made.');
        $this->assertSame((string) count($made), $parameters['madeCount']);
        $this->assertContains(KeySummaries::NONE, explode(', ', (string) $parameters['madeNames']), 'Its name is beside it, for a confirmed address.');
        $this->assertContains('Another key', explode(', ', (string) $parameters['madeNames']));
        $this->assertSame('0', $parameters['replacedCount']);
        $this->assertSame(KeySummaries::NONE, $parameters['replaced']);
    }

    #[Group('slow')]
    public function test_an_address_nobody_confirmed_is_told_the_short_ids_and_counts_and_no_name(): void
    {
        $admin = $this->admin();
        // A person who signs in is written to at their sign-in address or one they confirmed (MEM-21), so
        // the address nobody confirmed is that of a system admin with no sign-in.
        $unconfirmed = $this->app->make(PersonFixture::class)->person();
        $this->app->make(SystemAdmins::class)->make($unconfirmed);
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view'], ['name' => 'Typed by its maker '.$this->ids->next()->value]);
        $shortId = $this->shortIdsOf([$made['id']])[$made['id']];

        $this->travelTo(CarbonImmutable::now('UTC')->addDay()->startOfDay()->addHours(KeySummaries::SENT_FROM_HOUR));
        $this->runJob();

        $sent = $this->summariesOf($unconfirmed->id);
        $this->assertCount(1, $sent);
        $parameters = json_decode($sent[0]->parameters, true);
        $this->assertIsArray($parameters);
        $this->assertContains($shortId, explode(', ', (string) $parameters['made']));
        $this->assertSame((string) count(explode(', ', (string) $parameters['made'])), $parameters['madeCount']);
        $this->assertSame('0', $parameters['replacedCount'], 'Nothing was replaced, and the count says so whatever the names say.');
        $this->assertSame(KeySummaries::NONE, $parameters['replaced']);
        $this->assertStringNotContainsString('Typed by its maker', (string) json_encode($parameters));
        $this->assertNotSame(KeySummaries::NONE, $parameters['madeNames']);
        $this->assertSame($parameters['madeNames'], $parameters['replacedNames'], 'Both lists of names are the same neutral words.');
    }

    #[Group('slow')]
    public function test_an_admin_made_on_the_eighth_day_is_handed_nothing_of_the_seven_before(): void
    {
        $first = $this->systemAdmin();
        $start = CarbonImmutable::now('UTC')->startOfDay();
        for ($day = 0; $day < KeySummaries::DAYS_CAUGHT_UP; $day++) {
            $this->travelTo($start->addDays($day)->addHours(14));
            $this->makeKey($this->admin()['headers'], ['system.integrationKey.view']);
        }
        // The scheduler is down for the seven days; on the eighth a second system admin is made.
        $this->travelTo($start->addDays(KeySummaries::DAYS_CAUGHT_UP)->addHours(7));
        $later = $this->systemAdmin();
        $this->makeKey($later['headers'], ['system.integrationKey.view']);
        $this->travelTo($start->addDays(KeySummaries::DAYS_CAUGHT_UP)->addHours(KeySummaries::SENT_FROM_HOUR));
        $this->runJob();

        $this->assertCount(KeySummaries::DAYS_CAUGHT_UP, $this->summariesOf($first['person']->id), 'The first admin is handed each of the seven days.');
        $this->assertSame([], $this->summariesOf($later['person']->id), 'The days before they held the role are not handed to them.');
        $this->travel(1)->days();
        $this->runJob();
        $handed = $this->summariesOf($later['person']->id);
        $this->assertCount(1, $handed, 'The day they were made, which they held the role before it ended, is.');
        $parameters = json_decode($handed[0]->parameters, true);
        $this->assertIsArray($parameters);
        $this->assertSame($start->addDays(KeySummaries::DAYS_CAUGHT_UP)->format('Y-m-d'), $parameters['day']);
    }

    public function test_the_summary_is_declared_and_scheduled_every_hour(): void
    {
        $entry = $this->app->make(NotificationCatalogue::class)->find(KeySummaries::NOTIFICATION_KEY);
        $this->assertNotNull($entry);
        $this->assertFalse($entry->canBeTurnedOff);

        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === SendKeySummaries::class));
        $this->assertCount(1, $events);
        $this->assertSame('0 * * * *', $events[0]->expression);
    }

    /**
     * A system admin signed in now, whose address for messages is known to be theirs, so a summary to it
     * names the keys.
     *
     * @return array{personId: string, headers: array<string, string>, person: Person}
     */
    private function systemAdmin(): array
    {
        $admin = $this->admin();
        $this->app->make(SystemAdmins::class)->make($admin['person']);
        $address = (string) (new ContactPoint)->newQuery()->where('person_id', $admin['person']->id)->where('for_messages', true)->where('type', 'email')->value('value');
        $this->assertSame(SignInAddressOutcome::Changed, $this->app->make(SignInAddresses::class)->changeOwn($admin['person'], $address));

        return ['personId' => $admin['personId'], 'headers' => $admin['headers'], 'person' => $admin['person']];
    }

    /**
     * Read the settings with the organization in a time zone of its own.
     *
     * @param  string  $zone  The zone's name.
     */
    private function inZone(string $zone): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->app->instance(SettingsReader::class, new StaticSettings([...$values, SystemSettings::ORGANIZATION_TIME_ZONE => $zone]));
        $this->app->forgetInstance(KeySummaries::class);
    }

    /**
     * Run the job as a tick does.
     */
    private function runJob(): void
    {
        $this->app->call([new SendKeySummaries, 'handle']);
    }

    /**
     * The summaries a person was sent.
     *
     * @param  int  $personKey  The person's row key.
     * @return list<Message>
     */
    private function summariesOf(int $personKey): array
    {
        return array_values((new Message)->newQuery()->where('person_id', $personKey)->where('notification_key', KeySummaries::NOTIFICATION_KEY)->orderBy('id')->get()->all());
    }

    /**
     * The short ids of keys, by their ids.
     *
     * @param  list<string>  $ids  The keys' ids.
     * @return array<string, string>
     */
    private function shortIdsOf(array $ids): array
    {
        $shortIds = [];
        foreach ($ids as $id) {
            $shortIds[$id] = (string) $this->callOperation('GET', '/api/v1/integrationKeys/'.$id, headers: $this->admin()['headers'])->json('publicId');
        }

        return $shortIds;
    }
}
