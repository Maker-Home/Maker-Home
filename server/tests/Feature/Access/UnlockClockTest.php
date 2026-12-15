<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\Access\UnlockChanges;
use App\Enums\Catalogue\HookName;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Jobs\Access\AnnounceHardwareChanged;
use App\Jobs\Access\AnnounceUnlockChanges;
use App\Jobs\Access\QueueUnlockMoments;
use App\Models\Areas\Area as Place;
use App\Models\Sessions\Session;
use App\Models\Tools\Tool;
use App\Services\Access\UnlockMoments;
use App\Services\Sessions\SessionRepository;
use App\Support\Sessions\SessionAccess;
use App\Support\Sessions\SessionPlaceInput;
use Carbon\CarbonImmutable;
use Database\Fixtures\CategoryFixture;
use Database\Fixtures\SessionFixture;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Areas\AreasTestCase;

/**
 * A door or a tool that the clock unlocks or locks is told at its own second (docs/design.md HW-7, EVT-39,
 * HW-16): the job of each minute queues an announcement for each moment of the minute after next, an
 * session's span and an admin's unlock alike; that announcement tells the hardware at the place; a change of
 * a session's unlocks tells the hardware there at once and queues the moments before the clock looks next;
 * and a session keeps a tool switched on for anyone, as it keeps a door unlocked.
 *
 * The clock is stopped at the start of a minute.
 */
final class UnlockClockTest extends AreasTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::now()->utc()->startOfMinute());
    }

    public function test_the_job_of_each_minute_sets_each_moment_of_the_minute_after_next_for_its_second(): void
    {
        $as = $this->manager()['headers'];
        $door = $this->area($as);
        $tool = $this->tool($as);
        $reader = $this->reader($as);
        $this->locate($as, $reader['id'], 'tool', $tool)->assertStatus(200);
        $this->sessionAt($door, CarbonImmutable::now()->addSeconds(75), 3600);
        $this->callOperationFromRead('POST', '/api/v1/hardware/'.$reader['id'].'/unlock', ['seconds' => 100], $as)->assertStatus(200);
        Bus::fake([AnnounceHardwareChanged::class]);

        $queued = $this->app->make(UnlockMoments::class)->queueWindow();

        $this->assertSame(2, $queued);
        Bus::assertDispatched(AnnounceHardwareChanged::class, fn (AnnounceHardwareChanged $job): bool => ! $job->atTool && $job->placeKey === $this->areaKey($door) && $this->delayOf($job) === CarbonImmutable::now()->addSeconds(75)->getTimestamp());
        Bus::assertDispatched(AnnounceHardwareChanged::class, fn (AnnounceHardwareChanged $job): bool => $job->atTool && $job->placeKey === $this->toolKey($tool) && $this->delayOf($job) === CarbonImmutable::now()->addSeconds(100)->getTimestamp());
        $this->assertContains(AnnounceUnlockChanges::key(), array_map(static fn (mixed $event): ?string => $event->description, $this->app->make(Schedule::class)->events()));
    }

    public function test_the_announcement_tells_each_piece_at_its_place(): void
    {
        $as = $this->manager()['headers'];
        $tool = $this->tool($as);
        $there = $this->reader($as);
        $elsewhere = $this->reader($as);
        $this->locate($as, $there['id'], 'tool', $tool)->assertStatus(200);
        $this->locate($as, $elsewhere['id'], 'tool', $this->tool($as))->assertStatus(200);
        $before = count($this->hooks->announced);

        DB::transaction(fn (): mixed => $this->app->call([new AnnounceHardwareChanged($this->toolKey($tool), true), 'handle']));

        $told = array_slice($this->hooks->announced, $before);
        $this->assertSame([[HookName::HardwareChanged, ['hardwareId' => $there['id']], ['unlockedUntil', 'unlockedFor']]], $told);
    }

    public function test_an_events_change_tells_the_hardware_there_at_once_and_an_event_keeps_a_tool_on_for_anyone(): void
    {
        $as = $this->manager()['headers'];
        $tool = $this->tool($as);
        $reader = $this->reader($as);
        $this->locate($as, $reader['id'], 'tool', $tool)->assertStatus(200);
        $session = $this->sessionAt(null, CarbonImmutable::now()->subMinutes(5), 0);
        $before = count($this->hooks->announced);
        Bus::fake([QueueUnlockMoments::class]);
        // The sessions' book and the access part's answer to it hold the dispatcher they were made with.
        foreach ([UnlockChanges::class, SessionRepository::class] as $holdsBus) {
            $this->app->forgetInstance($holdsBus);
        }
        $this->forgetBuiltServices();

        $toolKey = $this->toolKey($tool);
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->setAccess($session, new SessionAccess([], [$toolKey => false], 900, 900, false, [], [$toolKey => 1800])));

        $told = array_values(array_filter(array_slice($this->hooks->announced, $before), static fn (array $hook): bool => $hook[0] === HookName::HardwareChanged));
        $this->assertSame([['hardwareId' => $reader['id']]], array_map(static fn (array $hook): array => $hook[1], $told));
        Bus::assertDispatched(QueueUnlockMoments::class, static fn (QueueUnlockMoments $job): bool => $job->toolKeys === [$toolKey]);
        $until = $this->current($reader['key'])->assertStatus(200)->json('hardware.unlockedUntil');
        $this->assertIsString($until);
        $this->assertTrue(CarbonImmutable::parse($until)->equalTo(CarbonImmutable::now()->subMinutes(5)->addSeconds(1800)), 'From the window\'s opening, for the time stored.');
    }

    /**
     * A session whose window opens at a moment, keeping a door unlocked for so long, or none.
     *
     * @param  ?string  $doorId  The door's id; null for none.
     * @param  CarbonImmutable  $opens  When the window opens.
     * @param  int  $seconds  How long.
     */
    private function sessionAt(?string $doorId, CarbonImmutable $opens, int $seconds): Session
    {
        $session = $this->app->make(SessionFixture::class)->event('Door night', [$this->app->make(CategoryFixture::class)->category()], new SessionPlaceInput(SessionPlaceType::Elsewhere, words: 'Sample bench'), $opens->addMinutes(15)->toDateTimeImmutable(), ['private' => false, 'registration' => SessionRegistration::None], publish: true);
        if ($doorId !== null) {
            $door = $this->areaKey($doorId);
            $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->setAccess($session, new SessionAccess([$door], [], 900, 900, false, [$door => $seconds])));
        }

        return $session;
    }

    /**
     * The moment a queued job is made available at, as a Unix time.
     *
     * @param  AnnounceHardwareChanged  $job  The job.
     */
    private function delayOf(AnnounceHardwareChanged $job): ?int
    {
        return $job->delay instanceof \DateTimeInterface ? $job->delay->getTimestamp() : null;
    }

    /**
     * The row key of an area, by its id.
     *
     * @param  string  $areaId  The area's id.
     */
    private function areaKey(string $areaId): int
    {
        return $this->stored(Place::class)->where('public_id', $areaId)->firstOrFail()->id;
    }

    /**
     * The row key of a tool, by its id.
     *
     * @param  string  $toolId  The tool's id.
     */
    private function toolKey(string $toolId): int
    {
        return $this->stored(Tool::class)->where('public_id', $toolId)->firstOrFail()->id;
    }
}
