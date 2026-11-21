<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordAnswer;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Http\Controllers\Api\Channels\ReadAutomaticChannel;
use App\Http\Resources\Channels\AutomaticChannel as AutomaticChannelAnswer;
use App\Jobs\Channels\SyncAutomaticChannels;
use App\Models\Channels\AutomaticChannel;
use App\Services\Channels\AutomaticChannelPathResolver;
use App\Services\Channels\AutomaticChannels;
use App\Services\Channels\ChannelAnswers;
use App\Services\Channels\ChannelsReferenceHolder;
use App\Services\Integrations\PluginDependents;
use App\Support\Api\LockedRowAnswer;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Channels\ChannelNotices;
use App\Support\Channels\ChannelSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The channels part (docs/design.md SLK-4, D96, D288, INT-15): automatic channels, each a channel at a
 * chat plugin that follows a set of people, and the run that keeps each to its set.
 *
 * It resolves the path parameter `automaticChannelId`, and answers an automatic channel as its read gives
 * it for the check of a write's `If-Match`; declares the bound on removals in one run and its
 * check; registers the run as a job a person may schedule and schedules it every ten minutes; declares
 * its three notices; moves a merged person's working rows; and says that a chat plugin with automatic
 * channels still serves them, so it is not switched off while it has any. Its operations are in
 * `routes/api/channels.php`.
 */
final class ChannelsServiceProvider extends ServiceProvider
{
    /**
     * Declare the path parameter, the setting, the job, the notices, the merge and what a plugin serves.
     */
    public function boot(): void
    {
        $paths = $this->app->make(PathRecords::class);
        $paths->register('automaticChannelId', fn (): PathRecordResolver => $this->app->make(AutomaticChannelPathResolver::class));
        $paths->registerAnswer('automaticChannelId', fn (): PathRecordAnswer => new LockedRowAnswer($this->app->make(ReadPermission::class), 'automaticChannelId', AutomaticChannel::class, ReadAutomaticChannel::class, fn (AutomaticChannel $channel): AutomaticChannelAnswer => $this->app->make(ChannelAnswers::class)->one($channel)));

        $this->app->make(SettingDeclarations::class)->declare(ChannelSettings::declaration());
        $this->app->make(SettingChecks::class)->add(ChannelSettings::REMOVALS_PER_RUN, SettingChecks::between(1, ChannelSettings::MOST_REMOVALS_PER_RUN));

        $this->app->make(SchedulableJobs::class)->register(SyncAutomaticChannels::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(SyncAutomaticChannels::class)->name(SyncAutomaticChannels::key())->everyTenMinutes();
        });

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (ChannelNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ChannelsReferenceHolder::class));

        // An automatic channel at a chat plugin sends it work (INT-15), so it is switched off only once none is left.
        $this->app->make(PluginDependents::class)->add(function (InstalledPlugin $plugin): ?string {
            $count = $plugin->recordId === null ? 0 : $this->app->make(AutomaticChannels::class)->countAt($plugin->recordId);

            return $count === 0 ? null : "{$count} automatic channels add and remove people at it; delete them first.";
        });
    }
}
