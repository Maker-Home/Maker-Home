<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ProviderState;
use App\Services\Imports\ImportEngine;
use App\Services\Integrations\ProviderAdministration;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Imports\ImportRunRecord;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * An import source with a run under way still depends on being there (docs/design.md INT-15, MIG-3):
 * it is not switched off until the run has ended.
 */
final class ImportSourceDependentsTest extends ImportsTestCase
{
    public function test_a_source_with_a_run_waiting_is_not_switched_off_until_the_run_has_ended(): void
    {
        $source = $this->source();
        $run = $this->runs()->start($source, true, null, $this->ids->next());
        $this->assertInstanceOf(ImportRunRecord::class, $run);

        $waiting = $this->switchOff($source);
        $this->app->make(ImportEngine::class)->run($run->publicId->value);
        $ended = $this->switchOff($source);

        $this->assertInstanceOf(Refusal::class, $waiting);
        $this->assertSame(RefusalCode::StillDependedOn, $waiting->code);
        $this->assertStringContainsString('An import run from it is waiting or running', $waiting->message);
        $this->assertInstanceOf(InstalledProvider::class, $ended);
        $this->assertSame(ProviderState::Off, $ended->state);
    }

    /**
     * Switch a provider off as an admin would, read as it is now.
     *
     * @param  InstalledProvider  $source  The provider.
     */
    private function switchOff(InstalledProvider $source): InstalledProvider|Refusal
    {
        $provider = $this->app->make(ProviderRegistry::class)->find($source->id->value);
        $this->assertNotNull($provider);
        $administration = $this->app->make(ProviderAdministration::class);

        return $this->actors->actingAs(FakeActorContext::person(), static fn (): InstalledProvider|Refusal => DB::transaction(static fn (): InstalledProvider|Refusal => $administration->changeState($provider, ProviderState::Off)));
    }
}
