<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\SignInAddresses;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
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
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\Support\IntegrationKeys\NotYetNotifier;
use Tests\Support\StaticSettings;

/**
 * The daily summary of the integration keys made and replaced (docs/design.md SEC-28, R72): each system
 * admin is told, from a decent hour of the organization's day, the names of the keys made and of those
 * given a new secret the day before; once a day, and not at all on a day with none. The day and the hour
 * are the organization's, in its own zone; a day not told by its end is told the day after; and an admin a
 * run cannot reach is handed it by a later run.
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

    public function test_the_keys_made_and_given_a_new_secret_are_named_to_each_system_admin_once_the_next_morning(): void
    {
        $admin = $this->admin([Area::System->value => Level::Manage]);
        $this->app->make(SystemAdmins::class)->make($admin['person']);
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $replaced = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $this->callOperation('POST', '/api/v1/integrationKeys/'.$replaced['id'].'/replacements', headers: $admin['headers'])->assertStatus(201);
        $names = $this->namesOf([$made['id'], $replaced['id']]);
        $summaries = $this->app->make(KeySummaries::class);

        $this->travelTo(CarbonImmutable::now('UTC')->addDay()->startOfDay()->addHours(KeySummaries::SENT_FROM_HOUR)->subMinute());
        $this->assertSame(0, $summaries->send(), 'Not before a decent hour.');
        $this->travel(1)->minutes();
        $this->runJob();
        $this->runJob();

        $this->assertCount(1, $this->summariesOf($admin['person']->id), 'Once a day, however often it runs.');
        [$madeNames, $replacedNames] = $summaries->madeAndReplaced(CarbonImmutable::now('UTC')->subDay()->startOfDay(), CarbonImmutable::now('UTC')->startOfDay());
        $this->assertSame([$names[$made['id']], $names[$replaced['id']]], array_values(array_intersect($madeNames, $names)));
        $this->assertSame([$names[$replaced['id']]], $replacedNames, 'Only the key given a new secret is named as replaced.');
    }

    public function test_a_day_with_no_key_made_or_replaced_sends_nothing(): void
    {
        $admin = $this->admin([Area::System->value => Level::Manage]);
        $this->app->make(SystemAdmins::class)->make($admin['person']);
        $this->travelTo(CarbonImmutable::now('UTC')->addDay()->startOfDay()->addHours(KeySummaries::SENT_FROM_HOUR + 1));

        $this->assertSame([[], []], $this->app->make(KeySummaries::class)->madeAndReplaced(CarbonImmutable::now('UTC')->subDay()->startOfDay(), CarbonImmutable::now('UTC')->startOfDay()));
        $this->assertSame(0, $this->app->make(KeySummaries::class)->send());
        $this->assertSame([], $this->summariesOf($admin['person']->id));
    }

    public function test_in_a_zone_west_of_utc_a_key_made_late_in_the_evening_is_told_from_nine_the_next_morning_there(): void
    {
        $this->inZone('Pacific/Honolulu');
        $evening = CarbonImmutable::now('Pacific/Honolulu')->startOfDay()->addHours(22)->addMinutes(30);
        $this->travelTo($evening);
        $admin = $this->systemAdmin();
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $name = $this->namesOf([$made['id']])[$made['id']];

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
        $this->assertContains($name, explode(', ', (string) $parameters['made']));
        $this->assertSame(KeySummaries::NONE, $parameters['replaced']);
    }

    public function test_a_day_not_told_by_its_end_is_told_the_day_after(): void
    {
        $admin = $this->systemAdmin();
        $day = CarbonImmutable::now('UTC');
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $name = $this->namesOf([$made['id']])[$made['id']];

        // The scheduler is down from the key's day until the morning of the day after the next.
        $this->travelTo($day->addDays(2)->startOfDay()->addHours(KeySummaries::SENT_FROM_HOUR + 1));
        $this->runJob();
        $this->runJob();

        $sent = $this->summariesOf($admin['person']->id);
        $this->assertCount(1, $sent);
        $parameters = json_decode($sent[0]->parameters, true);
        $this->assertIsArray($parameters);
        $this->assertSame($day->format('Y-m-d'), $parameters['day']);
        $this->assertContains($name, explode(', ', (string) $parameters['made']));
    }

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
        $name = $this->namesOf([$made['id']])[$made['id']];

        $this->travelTo($change->setTime(KeySummaries::SENT_FROM_HOUR + 1, 0));
        $this->runJob();

        $sent = $this->summariesOf($admin['person']->id);
        $this->assertCount(1, $sent);
        $parameters = json_decode($sent[0]->parameters, true);
        $this->assertIsArray($parameters);
        $this->assertSame($change->subDay()->format('Y-m-d'), $parameters['day']);
        $this->assertContains($name, explode(', ', (string) $parameters['made']));
    }

    public function test_an_admin_a_run_cannot_reach_is_handed_it_by_a_later_run(): void
    {
        $admin = $this->admin([Area::System->value => Level::Manage]);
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
        $admin = $this->admin([Area::System->value => Level::Manage]);
        $this->app->make(SystemAdmins::class)->make($admin['person']);
        $address = (string) (new ContactPoint)->newQuery()->where('person_id', $admin['person']->id)->where('for_messages', true)->where('kind', 'email')->value('value');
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
     * The names of keys, by their ids.
     *
     * @param  list<string>  $ids  The keys' ids.
     * @return array<string, string>
     */
    private function namesOf(array $ids): array
    {
        $names = [];
        foreach ($ids as $id) {
            $names[$id] = (string) $this->callOperation('GET', '/api/v1/integrationKeys/'.$id, headers: $this->admin()['headers'])->json('name');
        }

        return $names;
    }
}
