<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\ProviderSettings;
use App\Enums\Integrations\MessageChannel;
use App\Enums\Integrations\MessageTransportAbility;
use Tests\Support\Integrations\Conformance\MessageTransportConformance;
use Tests\Support\Integrations\MemoryProviderStore;
use Tests\Support\Integrations\Providers\TinyEcho\TinyEchoTransport;
use Tests\Support\Integrations\StoppedClock;

/**
 * The tiny provider the registry is proven with passes its contract's conformance suite, as a provider's
 * own test does (docs/design.md INT-5).
 */
final class TinyEchoTransportTest extends MessageTransportConformance
{
    /**
     * The provider, with its key set and a store in memory.
     */
    #[\Override]
    protected function transport(): MessageTransport
    {
        return new TinyEchoTransport(
            new ProviderContext('TinyEcho', new ProviderSettings(['apiKey' => 'a-key-for-the-test']), new MemoryProviderStore),
            new StoppedClock(new \DateTimeImmutable('@1800000000')),
        );
    }

    /**
     * What its manifest declares.
     *
     * @return list<MessageTransportAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return [MessageTransportAbility::CarriesEmail];
    }

    /**
     * An email address.
     *
     * @param  MessageChannel  $channel  The channel, which is email.
     */
    #[\Override]
    protected function addressOn(MessageChannel $channel): string
    {
        return 'someone@example.org';
    }

    /**
     * It reaches no shared place.
     */
    #[\Override]
    protected function sharedPlace(): string
    {
        return '';
    }
}
