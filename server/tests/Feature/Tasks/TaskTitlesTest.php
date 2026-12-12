<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Integrations\PluginFaultType;
use App\Enums\RateLimits\SecurityEventType;
use App\Services\Integrations\PluginFaults;
use App\Services\JobQueue\StuckJobWatch;
use App\Services\RateLimits\SecurityEvents;
use App\Support\JobQueue\QueuedJobDetails;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Support\Facades\DB;
use Tests\Support\JobQueue\WriteThingJob;

/**
 * What each item of the two task lists that count repeats says it is, its title (docs/design.md QUE-2, LOG-5,
 * SEC-28): a logged error and a scheduled job's failed run by the first line of the newest line, a job a
 * worker holds too long by what it is, a plugin's fault by its plugin and its words, and the counts of a
 * security event by their type, since the count is a column of its own. A failed job and a failed delivery are made by a worker, so
 * their titles are proven where a worker runs ({@see SystemFaultsOfOtherPartsTest}).
 */
final class TaskTitlesTest extends TasksTestCase
{
    public function test_each_type_of_fault_and_a_security_event_gives_its_title(): void
    {
        $words = self::words();
        $logged = $this->logError("The sample export of {$words} failed\nat line 4 of the sample file");
        $run = $this->logError("The sample scheduled job {$words} ended with an error", ['job' => 'scheduledJob:'.$this->ids->next()->value]);
        $transport = $this->transport();
        $this->app->make(PluginFaults::class)->record($transport, 'send', PluginFaultType::TimedOut, "The sample service {$words} did not answer");
        $fault = (string) DB::table('plugin_faults')->where('summary', "The sample service {$words} did not answer")->value('public_id');
        $taskList = 'taskListsTest'.$this->ids->next()->value;
        DB::transaction(fn (): mixed => $this->app->make(Dispatcher::class)->dispatch((new WriteThingJob('held'.$this->ids->next()->value))->onQueue($taskList)));
        $job = (string) QueuedJobDetails::fromPayload((array) json_decode((string) DB::table('jobs')->where('queue', $taskList)->value('payload'), true))?->id;
        $held = $this->app->make(QueueFactory::class)->connection()->pop($taskList);
        $this->assertNotNull($held, 'A worker holds it.');
        $subject = '198.51.100.'.random_int(1, 254).' '.$words;
        $events = $this->app->make(SecurityEvents::class);
        foreach (range(1, $this->app->make(SettingsReader::class)->integer(RateLimitSettings::alertAt(SecurityEventType::BadCredential)) + 1) as $counted) {
            $events->countRefusal(SecurityEventType::BadCredential, $subject);
        }
        $this->travel(StuckJobWatch::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();

        $faults = $this->titlesOf(TaskListKey::SystemFaults);
        $securityEvents = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::SecurityEvents)?->reader()->list() ?? [];
        $held->delete();

        $cases = [
            'a logged error, by the first line of its newest line' => [$faults[$logged] ?? null, "The sample export of {$words} failed"],
            'a scheduled job\'s failed run, by its line' => [$faults[$run] ?? null, "The sample scheduled job {$words} ended with an error"],
            'a plugin\'s fault, by its plugin and its words' => [$faults[$fault] ?? null, $transport->name().": The sample service {$words} did not answer"],
            'a job held too long' => [$faults[$job] ?? null, 'A background task is taking too long'],
        ];
        foreach ($cases as $case => [$title, $expected]) {
            $this->assertSame($expected, $title, $case);
        }
        $counts = array_values(array_filter($securityEvents, static fn (TaskDetails $detail): bool => $detail->securityEvent?->subject === $subject));
        $this->assertSame(['A sign-in or key that was not accepted'], array_map(static fn (TaskDetails $detail): ?string => $detail->title, $counts), 'the counts of a security event, by their type alone, since the count is a column of its own');
    }

    /**
     * The titles of a task list's tasks now, by the id of the record of each one's newest occurrence.
     *
     * @param  TaskListKey  $taskList  The task list.
     * @return array<string, ?string>
     */
    private function titlesOf(TaskListKey $taskList): array
    {
        $titles = [];
        foreach ($this->app->make(TaskListDeclarations::class)->find($taskList)?->reader()->list() ?? [] as $detail) {
            $titles[$detail->recordId->value] = $detail->title;
        }

        return $titles;
    }
}
