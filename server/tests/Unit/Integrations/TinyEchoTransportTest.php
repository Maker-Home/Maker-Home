<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Integrations\MessageChannel;
use App\Enums\Integrations\MessageTransportAbility;
use Tests\Support\Integrations\Conformance\MessageTransportInterfaceConformance;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\Plugins\TinyEcho\TinyEchoTransport;
use Tests\Support\Integrations\StoppedClock;

/**
 * The tiny plugin the registry is proven with passes its contract's conformance suite, as a plugin's
 * own test does (docs/design.md INT-5).
 */
final class TinyEchoTransportTest extends MessageTransportInterfaceConformance
{
    /**
     * The plugin, with its key set and a store in memory.
     */
    #[\Override]
    protected function transport(): MessageTransportInterface
    {
        return new TinyEchoTransport(
            new PluginContext('TinyEcho', new PluginSettings(['apiKey' => 'a-key-for-the-test']), new MemoryPluginStore),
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
