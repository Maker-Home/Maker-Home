<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * What still depends on a provider (docs/design.md INT-15): a provider is switched off only when nothing
 * does. Each part that keeps something a provider serves (calls waiting on the webhook queue, stored
 * payment methods, messages still being delivered) adds a check in its own service provider, and a
 * check names what still depends, or answers null.
 */
final class ProviderDependents
{
    /** @var list<\Closure(InstalledProvider): ?string> The checks. */
    private array $checks = [];

    /**
     * Add a check.
     *
     * @param  \Closure(InstalledProvider): ?string  $check  What still depends on the provider, in words for
     *                                                       an admin; null when nothing of its part does.
     */
    public function add(\Closure $check): void
    {
        $this->checks[] = $check;
    }

    /**
     * Whether nothing still depends on a provider.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @return true|Refusal A refusal with code `stillDependedOn` that names what does.
     */
    public function nothingDependsOn(InstalledProvider $provider): true|Refusal
    {
        $reasons = [];
        foreach ($this->checks as $check) {
            $reason = $check($provider);
            if ($reason !== null) {
                $reasons[] = $reason;
            }
        }
        if ($reasons === []) {
            return true;
        }

        return new Refusal(
            RefusalCode::StillDependedOn,
            "The {$provider->name()} provider cannot be switched off yet: ".implode(' ', $reasons),
            'Something still depends on the provider; wind it down through closing or history only first.',
        );
    }
}
