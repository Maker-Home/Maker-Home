<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Jobs\IntegrationKeys\SendKeySummaries;
use App\Models\Notifications\Message;
use App\Services\IntegrationKeys\KeySummaries;
use App\Support\Notifications\NotificationCatalogue;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

/**
 * The daily summary of the integration keys made and replaced (docs/design.md SEC-28, R72): each system
 * admin is told, from a decent hour of the organization's day, the names of the keys made and of those
 * given a new secret the day before; once a day, and not at all on a day with none.
 */
final class KeySummariesTest extends IntegrationKeysTestCase
{
    /** How many tests of the class have started, so each works on a day of its own. */
    private static int $started = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // Far ahead, on a day no other test makes a key on.
        $this->travelTo(CarbonImmutable::now('UTC')->addYears(40)->addDays(3 * self::$started++)->startOfDay()->addHours(14));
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
