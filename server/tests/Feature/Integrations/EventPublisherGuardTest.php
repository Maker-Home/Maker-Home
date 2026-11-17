<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Capabilities\EventListingMeeting;
use App\Contracts\Capabilities\EventListingRequest;
use App\Contracts\Capabilities\EventPublisherInterface;
use App\Contracts\Capabilities\PostedEventListing;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventRegistration;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Enums\Integrations\PluginWork;
use App\Services\Integrations\GuardedEventPublisherPlugin;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\ScriptedEventPublisher;

/**
 * The guard of the event publisher's contract (docs/design.md INT-11, INT-12, INT-15, EVT-13, P8): the
 * registry hands a publisher only inside its guard; a publisher that throws, answers nonsense or runs past
 * its time is a fault recorded with what it was asked, answered as `unavailable`; a refusal of its own
 * passes through; a post that ran past its time is still answered as posted, and a change that did is asked
 * again; one kept for history only is asked to do nothing; and one of another version is handed to nothing.
 */
final class EventPublisherGuardTest extends IntegrationsTestCase
{
    public function test_a_publisher_in_use_is_handed_inside_its_guard_and_posts_changes_and_cancels(): void
    {
        $plugin = $this->enable($this->placePublisher());
        $registry = $this->app->make(PluginRegistry::class);
        $publisher = $registry->eventPublisher($plugin);
        $this->assertInstanceOf(GuardedEventPublisherPlugin::class, $publisher);
        $listing = $this->listing();

        $posted = $publisher->post($listing);

        $this->assertInstanceOf(PostedEventListing::class, $posted);
        $this->assertSame('scripted-'.$listing->idempotencyKey, $posted->outsideId);
        $this->assertTrue($publisher->change($posted->outsideId, $listing));
        $this->assertTrue($publisher->cancel($posted->outsideId, $listing));
        $this->assertInstanceOf(SelfTestOutcome::class, $publisher->selfTest());
        $this->assertContains($plugin->name(), array_map(static fn (InstalledPlugin $one): string => $one->name(), $registry->ofCapability(Capability::EventPublisherInterface)));
        $this->assertSame(0, $this->faults($plugin));
    }

    public function test_a_publisher_that_throws_is_a_fault_kept_with_what_it_was_asked_and_answered_as_unavailable(): void
    {
        $plugin = $this->enable($this->placePublisher());
        $this->script->misbehave($plugin->name(), 'post', 'throw');

        $answer = $this->publisher($plugin)->post($this->listing());

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(RefusalCode::Unavailable, $answer->code, 'The job queue asks it again.');
        $fault = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->first();
        $this->assertNotNull($fault);
        $this->assertSame(['threw', 'eventPublisherInterface.post', 'It threw RuntimeException.'], [$fault->type, $fault->action, $fault->summary]);
    }

    public function test_a_publisher_that_answers_nonsense_is_a_fault_of_that_type(): void
    {
        $plugin = $this->enable($this->placePublisher());
        $this->script->misbehave($plugin->name(), 'change', 'nonsenseValue');

        $answer = $this->publisher($plugin)->change('scripted-one', $this->listing());

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(RefusalCode::Unavailable, $answer->code);
        $this->assertSame(['nonsense'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all());
    }

    public function test_a_refusal_of_its_own_passes_through_and_is_no_fault(): void
    {
        $plugin = $this->enable($this->placePublisher());
        $this->script->misbehave($plugin->name(), 'post', 'refuse');

        $answer = $this->publisher($plugin)->post($this->listing());

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(RefusalCode::PermissionMissing, $answer->code, 'Any refusal but unavailable leaves the listing for a person to post.');
        $this->assertSame(0, $this->faults($plugin));
    }

    public function test_a_post_that_ran_past_its_time_is_answered_as_posted_and_a_late_change_is_asked_again(): void
    {
        $plugin = $this->enable($this->placePublisher());
        $this->script->misbehave($plugin->name(), 'post', 'slow');
        $this->script->misbehave($plugin->name(), 'cancel', 'slow');
        $publisher = $this->publisher($plugin);
        $listing = $this->listing();

        $posted = $publisher->post($listing);
        $canceled = $publisher->cancel('scripted-one', $listing);

        $this->assertInstanceOf(PostedEventListing::class, $posted, 'The place took it, so it is recorded as posted and never posted again.');
        $this->assertInstanceOf(Refusal::class, $canceled, 'A cancellation asked again does no harm, so a late one is not used.');
        $this->assertSame(RefusalCode::Unavailable, $canceled->code);
        $this->assertSame(['timedOut', 'timedOut'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all());
    }

    public function test_a_publisher_kept_for_history_only_is_asked_to_post_change_or_cancel_nothing(): void
    {
        $plugin = $this->enable($this->placePublisher(), PluginState::HistoryOnly);
        $registry = $this->app->make(PluginRegistry::class);
        $listing = $this->listing();

        $new = $registry->eventPublisher($plugin);
        $past = $registry->eventPublisher($plugin, PluginWork::Past);
        $this->assertInstanceOf(EventPublisherInterface::class, $past);
        $answers = [$past->post($listing), $past->change('scripted-one', $listing), $past->cancel('scripted-one', $listing)];

        $this->assertInstanceOf(Refusal::class, $new);
        $this->assertSame(RefusalCode::Unavailable, $new->code);
        foreach ($answers as $answer) {
            $this->assertInstanceOf(Refusal::class, $answer);
            $this->assertStringContainsString('history only', $answer->message);
        }
        $this->assertSame([], $this->script->processed[$plugin->name()] ?? [], 'The plugin was never asked.');
    }

    public function test_a_closing_publisher_changes_and_cancels_what_it_posted_and_posts_nothing_new(): void
    {
        $plugin = $this->enable($this->placePublisher(), PluginState::Closing);
        $registry = $this->app->make(PluginRegistry::class);

        $new = $registry->eventPublisher($plugin);
        $ongoing = $registry->eventPublisher($plugin, PluginWork::Ongoing);

        $this->assertInstanceOf(Refusal::class, $new);
        $this->assertInstanceOf(EventPublisherInterface::class, $ongoing);
        $this->assertTrue($ongoing->change('scripted-one', $this->listing()));
    }

    public function test_a_publisher_built_for_another_version_or_of_another_type_is_handed_to_nothing(): void
    {
        $old = $this->plugin($this->placePublisher(['contractVersion' => '0']));
        $transport = $this->enable($this->placePlugin());
        $registry = $this->app->make(PluginRegistry::class);

        $oldAnswer = $registry->eventPublisher($old);
        $otherAnswer = $registry->eventPublisher($transport);

        $this->assertStringContainsString('this server takes version '.EventPublisherInterface::VERSION, (string) $old->unfit);
        $this->assertInstanceOf(Refusal::class, $oldAnswer);
        $this->assertSame(RefusalCode::InterfaceVersionMismatch, $oldAnswer->code);
        $this->assertInstanceOf(Refusal::class, $otherAnswer);
        $this->assertSame(RefusalCode::NotFound, $otherAnswer->code);
    }

    /**
     * Place a scripted event publisher, with whatever the test changes in its manifest.
     *
     * @param  array<string, mixed>  $changes  What differs from a publisher's manifest.
     * @return string The plugin's name.
     */
    private function placePublisher(array $changes = []): string
    {
        return $this->placePlugin([
            'capability' => 'eventPublisherInterface',
            'contractVersion' => EventPublisherInterface::VERSION,
            'class' => ScriptedEventPublisher::class,
            'abilities' => [],
            'settings' => [],
            'leastAuthority' => 'A key that can only post events.',
            'services' => [],
            'webhook' => null,
            ...$changes,
        ]);
    }

    /**
     * A publisher in use, as the registry hands it for new work.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function publisher(InstalledPlugin $plugin): EventPublisherInterface
    {
        $publisher = $this->app->make(PluginRegistry::class)->eventPublisher($plugin);
        $this->assertInstanceOf(EventPublisherInterface::class, $publisher);

        return $publisher;
    }

    /**
     * A listing of one meeting a week from now, with a key of its own.
     */
    private function listing(): EventListingRequest
    {
        $startsAt = $this->app->make(ClockInterface::class)->now()->modify('+7 days');

        return new EventListingRequest('listing-'.$this->ids->next()->value, 'Intro to the laser cutter', 'Learn to cut and engrave safely.', 'https://members.example.org/events/intro', [new EventListingMeeting($startsAt, $startsAt->modify('+2 hours'))], 'The workshop', EventRegistration::Here);
    }

    /**
     * How many faults are kept for a plugin.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function faults(InstalledPlugin $plugin): int
    {
        return DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->count();
    }
}
