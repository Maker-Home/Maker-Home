<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

/**
 * `mh providers waiting` (docs/design.md INT-12, SEC-25): after an update it names each provider in use
 * whose folder changed, which the registry hands to nothing until an admin gives it its state again, and
 * it fails while any does.
 */
final class ProvidersWaitingCommandTest extends IntegrationsTestCase
{
    public function test_a_provider_in_use_whose_folder_changed_is_named_with_why_and_one_that_is_off_is_not(): void
    {
        $changed = $this->enable($this->placeProvider());
        $off = $this->provider($this->placeProvider());
        foreach ([$changed, $off] as $provider) {
            $manifest = $this->folders->root.'/'.$provider->name().'/manifest.json';
            file_put_contents($manifest, str_replace('"1.0.0"', '"2.0.0"', (string) file_get_contents($manifest)));
        }
        $this->placeProvider();

        [$exit, $output] = $this->runCommand('mh:providers:waiting');

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString($changed->name().' (inUse): Its folder is not the one an admin accepted (version 1.0.0 then, 2.0.0 now)', $output);
        $this->assertStringNotContainsString($off->name(), $output, 'A provider that is off waits for nothing.');
    }

    public function test_it_succeeds_once_an_admin_has_accepted_the_update(): void
    {
        $provider = $this->enable($this->placeProvider());
        $manifest = $this->folders->root.'/'.$provider->name().'/manifest.json';
        file_put_contents($manifest, str_replace('"1.0.0"', '"2.0.0"', (string) file_get_contents($manifest)));
        $this->placeProvider();
        $this->enable($provider->name());

        [$exit, $output] = $this->runCommand('mh:providers:waiting');

        $this->assertSame(0, $exit, $output);
        $this->assertStringNotContainsString($provider->name(), $output);
    }
}
