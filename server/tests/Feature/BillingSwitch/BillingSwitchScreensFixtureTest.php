<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Enums\Catalogue\RefusalCode;
use App\Providers\IntegrationsServiceProvider;
use App\Services\BillingSwitch\BillerSwitchReadiness;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Refusal;
use Database\Fixtures\BillingSwitchScreensFixture;
use Psr\Log\LoggerInterface;

/**
 * The fixture the browser spec of the Billing switch page builds on (docs/codingStandards.md, Tests): its
 * first member is ready to switch to billing here with nothing run, and its second is refused only because
 * the source still renews it. The import source is this test's own, in use; the development payment plugin
 * is read as the browser stage reads it.
 */
final class BillingSwitchScreensFixtureTest extends BillingSwitchTestCase
{
    public function test_its_member_is_ready_and_the_other_is_refused_as_the_source_still_renews_it(): void
    {
        $development = [base_path(IntegrationsServiceProvider::DEVELOPMENT_PLUGINS)];
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root, ...$development], $this->app->make(LoggerInterface::class), $development));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->forgetPart();

        $made = $this->app->make(BillingSwitchScreensFixture::class)->ground();

        $readiness = $this->app->make(BillerSwitchReadiness::class);
        $details = $readiness->getDetails([$made['membership'], $made['stillRenews']]);
        $this->assertSame([], $readiness->refusals($details[$made['membership']->id], null));
        $this->assertSame([RefusalCode::SourceStillRenews], array_map(static fn (Refusal $refusal): RefusalCode => $refusal->code, $readiness->refusals($details[$made['stillRenews']->id], null)));
    }
}
