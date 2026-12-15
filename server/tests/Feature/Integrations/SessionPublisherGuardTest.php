<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Capabilities\PublishedSessionListing;
use App\Contracts\Capabilities\SelfTestResult;
use App\Contracts\Capabilities\SessionListingDate;
use App\Contracts\Capabilities\SessionListingRequest;
use App\Contracts\Capabilities\SessionPublisherInterface;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Sessions\SessionRegistration;
use App\Services\Integrations\GuardedSessionPublisherPlugin;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\ScriptedSessionPublisher;

/**
 * The guard of the session publisher's contract (docs/design.md INT-11, INT-12, INT-15, EVT-13, P8): the
 * registry hands a publisher only inside its guard; a publisher that throws, answers nonsense or runs past
 * its time is a fault recorded with what it was asked, answered as `unavailable`; a refusal of its own
 * passes through; a post that ran past its time is still answered as posted, and a change that did is asked
 * again; and one of another version is handed to nothing.
 */
final class SessionPublisherGuardTest extends IntegrationsTestCase
{
    public function test_a_publisher_in_use_is_handed_inside_its_guard_and_posts_changes_and_cancels(): void
    {
        $plugin = $this->enable($this->placePublisher());
        $registry = $this->app->make(PluginRegistry::class);
        $publisher = $registry->sessionPublisher($plugin);
        $this->assertInstanceOf(GuardedSessionPublisherPlugin::class, $publisher);
        $listing = $this->listing();

        $posted = $publisher->publish($listing);

        $this->assertInstanceOf(PublishedSessionListing::class, $posted);
        $this->assertSame('scripted-'.$listing->idempotencyKey, $posted->externalId);
        $this->assertTrue($publisher->update($posted->externalId, $listing));
        $this->assertTrue($publisher->unpublish($posted->externalId, $listing));
        $this->assertInstanceOf(SelfTestResult::class, $publisher->selfTest());
        $this->assertContains($plugin->name(), array_map(static fn (InstalledPlugin $one): string => $one->name(), $registry->ofCapability(Capability::SessionPublisherInterface)));
        $this->assertSame(0, $this->faults($plugin));
    }

    public function test_a_publisher_that_throws_is_a_fault_kept_with_what_it_was_asked_and_answered_as_unavailable(): void
    {
        $plugin = $this->enable($this->placePublisher());
        $this->script->misbehave($plugin->name(), 'post', 'throw');

        $result = $this->publisher($plugin)->publish($this->listing());

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame(RefusalCode::Unavailable, $result->code, 'The job queue asks it again.');
        $fault = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->first();
        $this->assertNotNull($fault);
        $this->assertSame(['threw', 'sessionPublisherInterface.publish', 'It threw RuntimeException.'], [$fault->type, $fault->action, $fault->summary]);
    }

    public function test_a_publisher_that_answers_nonsense_is_a_fault_of_that_type(): void
    {
        $plugin = $this->enable($this->placePublisher());
        $this->script->misbehave($plugin->name(), 'change', 'nonsenseValue');

        $result = $this->publisher($plugin)->update('scripted-one', $this->listing());

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame(RefusalCode::Unavailable, $result->code);
        $this->assertSame(['nonsense'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all());
    }

    public function test_a_refusal_of_its_own_passes_through_and_is_no_fault(): void
    {
        $plugin = $this->enable($this->placePublisher());
        $this->script->misbehave($plugin->name(), 'post', 'refuse');

        $result = $this->publisher($plugin)->publish($this->listing());

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame(RefusalCode::PermissionMissing, $result->code, 'Any refusal but unavailable leaves the listing for a person to post.');
        $this->assertSame(0, $this->faults($plugin));
    }

    public function test_a_post_that_ran_past_its_time_is_answered_as_posted_and_a_late_change_is_asked_again(): void
    {
        $plugin = $this->enable($this->placePublisher());
        $this->script->misbehave($plugin->name(), 'post', 'slow');
        $this->script->misbehave($plugin->name(), 'cancel', 'slow');
        $publisher = $this->publisher($plugin);
        $listing = $this->listing();

        $posted = $publisher->publish($listing);
        $canceled = $publisher->unpublish('scripted-one', $listing);

        $this->assertInstanceOf(PublishedSessionListing::class, $posted, 'The place took it, so it is recorded as posted and never posted again.');
        $this->assertInstanceOf(Refusal::class, $canceled, 'A cancellation asked again does no harm, so a late one is not used.');
        $this->assertSame(RefusalCode::Unavailable, $canceled->code);
        $this->assertSame(['timedOut', 'timedOut'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all());
    }

    public function test_a_publisher_built_for_another_version_or_of_another_type_is_handed_to_nothing(): void
    {
        $old = $this->plugin($this->placePublisher(['contractVersion' => '0']));
        $transport = $this->enable($this->placePlugin());
        $registry = $this->app->make(PluginRegistry::class);

        $oldAnswer = $registry->sessionPublisher($old);
        $otherAnswer = $registry->sessionPublisher($transport);

        $this->assertStringContainsString('this server takes version '.SessionPublisherInterface::VERSION, (string) $old->unfit);
        $this->assertInstanceOf(Refusal::class, $oldAnswer);
        $this->assertSame(RefusalCode::InterfaceVersionMismatch, $oldAnswer->code);
        $this->assertInstanceOf(Refusal::class, $otherAnswer);
        $this->assertSame(RefusalCode::NotFound, $otherAnswer->code);
    }

    /**
     * Place a scripted session publisher, with whatever the test changes in its manifest.
     *
     * @param  array<string, mixed>  $changes  What differs from a publisher's manifest.
     * @return string The plugin's name.
     */
    private function placePublisher(array $changes = []): string
    {
        return $this->placePlugin([
            'capability' => 'sessionPublisherInterface',
            'contractVersion' => SessionPublisherInterface::VERSION,
            'class' => ScriptedSessionPublisher::class,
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
    private function publisher(InstalledPlugin $plugin): SessionPublisherInterface
    {
        $publisher = $this->app->make(PluginRegistry::class)->sessionPublisher($plugin);
        $this->assertInstanceOf(SessionPublisherInterface::class, $publisher);

        return $publisher;
    }

    /**
     * A listing of one date a week from now, with a key of its own.
     */
    private function listing(): SessionListingRequest
    {
        $startsAt = $this->app->make(ClockInterface::class)->now()->modify('+7 days');

        return new SessionListingRequest('listing-'.$this->ids->next()->value, 'Intro to the laser cutter', 'Learn to cut and engrave safely.', 'https://members.example.org/sessions/intro', [new SessionListingDate($startsAt, $startsAt->modify('+2 hours'))], 'The workshop', SessionRegistration::Here);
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
