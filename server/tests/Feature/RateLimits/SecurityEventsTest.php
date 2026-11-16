<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\WorkingTable;
use App\Jobs\RateLimits\PurgeSecurityEvents;
use App\Services\Audit\WorkingStore;
use App\Services\RateLimits\SecurityEvents;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SettingDeclarations;
use Illuminate\Database\Query\Builder;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * The security events (docs/design.md SEC-28): a refusal is counted on its window's one row, a new
 * window starts a new row, and the purge removes rows by age, a setting.
 */
final class SecurityEventsTest extends TestCase
{
    public function test_refusals_in_one_hour_are_one_row_and_the_next_hour_starts_another(): void
    {
        $this->travelTo(now()->startOfHour()->addMinutes(10));
        $events = $this->app->make(SecurityEvents::class);
        $subject = 'subject:'.bin2hex(random_bytes(8));

        $events->countRefusal(SecurityEventType::BadCredential, $subject);
        $events->countRefusal(SecurityEventType::BadCredential, $subject);
        $events->countRefusal(SecurityEventType::AddressBlocked, $subject);
        $this->travel(1)->hours();
        $events->countRefusal(SecurityEventType::BadCredential, $subject);

        $rows = $this->rows()->where('subject', $subject)->orderBy('id')->get(['type', 'count']);
        $this->assertSame([['badCredential', 2], ['addressBlocked', 1], ['badCredential', 1]], $rows->map(static fn (object $row): array => [$row->type, (int) $row->count])->all());
    }

    public function test_a_limit_is_counted_with_its_class_and_not_as_a_plain_refusal(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->app->make(SecurityEvents::class)->countRefusal(SecurityEventType::OverLimit, 'subject:limit');
    }

    public function test_the_purge_removes_rows_last_counted_before_the_days_the_setting_keeps(): void
    {
        $events = $this->app->make(SecurityEvents::class);
        $old = 'old:'.bin2hex(random_bytes(8));
        $recent = 'recent:'.bin2hex(random_bytes(8));
        $this->travelTo(now()->subDays(11));
        $events->countOverLimit(RateLimitClass::SignIn, CountedBy::Target, $old, now()->addSeconds(30));
        $this->travelBack();
        $this->travelTo(now()->subDays(9));
        $events->countOverLimit(RateLimitClass::SignIn, CountedBy::Target, $recent, now()->addSeconds(30));
        $this->travelBack();
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->app->instance(SettingsReader::class, new StaticSettings([...$values, RateLimitSettings::SECURITY_EVENT_KEEP_DAYS => 10]));
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);

        $this->app->call([new PurgeSecurityEvents, 'handle']);

        $this->assertSame(0, $this->rows()->where('subject', $old)->count());
        $this->assertSame(1, $this->rows()->where('subject', $recent)->count());
        $this->assertTrue($log->has('info', 'Security events purged'));
    }

    /**
     * A builder over the table.
     */
    private function rows(): Builder
    {
        return $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents);
    }
}
