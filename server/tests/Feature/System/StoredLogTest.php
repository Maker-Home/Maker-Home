<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\SettingsReader;
use App\Jobs\System\PurgeLogEntries;
use App\Support\SettingDeclarations;
use App\Support\System\StoredLogHandler;
use App\Support\System\SystemSettings;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\QueryException;
use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * The stored log (docs/design.md LOG-3, LOG-4, LOG-6, LOG-7): one more destination of the configured
 * channel, beside it and not in its place, at the level a setting gives; a line logged inside a
 * transaction that rolls back is still kept; a failure is kept as its description, never with a row's
 * values; and lines older than the setting keeps are purged.
 */
final class StoredLogTest extends TestCase
{
    private StaticSettings $settings;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $this->settings);
        // The channel and its stored-log destination are made again, on these settings.
        $this->app->forgetInstance(StoredLogHandler::class);
        $this->app->make(LogManager::class)->forgetChannel();
    }

    public function test_a_line_at_or_above_the_level_is_kept_beside_the_configured_destination_and_one_below_is_not(): void
    {
        $tag = $this->tag();
        $this->settings->set(SystemSettings::STORED_LOG_LEVEL, 'warning');

        $this->log()->info('Below the level', ['tag' => $tag]);
        $this->log()->warning('At the level', ['tag' => $tag]);

        $this->assertSame(['At the level'], $this->messages($tag));
        $this->assertStringContainsString($tag, (string) file_get_contents((string) config('logging.channels.file.path')));
    }

    public function test_a_line_logged_in_a_transaction_that_rolls_back_is_kept(): void
    {
        $tag = $this->tag();

        DB::beginTransaction();
        $this->log()->error('Logged before the rollback', ['tag' => $tag]);
        DB::rollBack();

        $this->assertSame(['Logged before the rollback'], $this->messages($tag));
    }

    public function test_a_failure_is_kept_as_its_description_without_the_values_of_a_row(): void
    {
        $tag = $this->tag();
        $value = 'value-'.$tag;
        try {
            DB::transaction(static fn (): bool => DB::statement('SELECT CAST(? AS integer)', [$value]));
            $this->fail('The statement should have failed.');
        } catch (QueryException $failure) {
            $this->log()->error('A statement failed', ['tag' => $tag, 'failure' => $failure]);
        }

        $context = DB::table('log_entries')->where('context', 'like', '%'.$tag.'%')->value('context');
        $this->assertIsString($context);
        $this->assertStringContainsString(QueryException::class, str_replace('\\\\', '\\', $context));
        $this->assertStringNotContainsString($value, $context);
    }

    public function test_the_lines_older_than_the_setting_keeps_are_purged(): void
    {
        $tag = $this->tag();
        $this->settings->set(SystemSettings::STORED_LOG_KEEP_DAYS, 10);
        $this->log()->error('Kept for ten days', ['tag' => $tag]);

        $this->travel(9)->days();
        $this->purge();
        $kept = $this->messages($tag);
        $this->travel(2)->days();
        $this->purge();

        $this->assertSame(['Kept for ten days'], $kept);
        $this->assertSame([], $this->messages($tag));
    }

    public function test_the_purge_is_on_the_schedule_daily(): void
    {
        $daily = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => $event->description === PurgeLogEntries::class,
        ));

        $this->assertCount(1, $daily);
        $this->assertSame('0 0 * * *', $daily[0]->expression);
    }

    /**
     * Run the daily purge, as the scheduler does.
     */
    private function purge(): void
    {
        $this->app->make(Container::class)->call([new PurgeLogEntries, 'handle']);
    }

    /**
     * The one logger, as every class is handed it.
     */
    private function log(): LoggerInterface
    {
        return $this->app->make(LoggerInterface::class);
    }

    /**
     * A tag of this test's own, to find its lines by.
     */
    private function tag(): string
    {
        return 'tag'.bin2hex(random_bytes(8));
    }

    /**
     * The messages of the stored lines that carry a tag, oldest first.
     *
     * @param  string  $tag  The tag.
     * @return list<string>
     */
    private function messages(string $tag): array
    {
        /** @var list<string> */
        return DB::table('log_entries')->where('context', 'like', '%"tag":"'.$tag.'"%')->orderBy('id')->pluck('message')->all();
    }
}
