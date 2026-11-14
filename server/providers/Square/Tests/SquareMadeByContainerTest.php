<?php

declare(strict_types=1);

namespace Providers\Square\Tests;

use App\Contracts\Capabilities\PaymentProvider;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\ProviderSettings;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Services\Integrations\ProviderFolders;
use Providers\Square\SquareApi;
use Providers\Square\SquareProvider;
use Providers\Square\SquareReading;
use Tests\Support\Integrations\MemoryProviderStore;
use Tests\TestCase;

/**
 * The Square provider is made by the application's container as the registry makes it (docs/design.md
 * INT-6, SEC-25): from its context and the services its manifest names, with every class of its own that
 * a constructor takes among those the registry gives its own HTTP client.
 */
final class SquareMadeByContainerTest extends TestCase
{
    /**
     * The container makes it from its context, and it is both a payment provider and a receiver.
     */
    public function test_the_container_makes_it_from_its_context_and_it_is_both_a_payment_provider_and_a_receiver(): void
    {
        $made = $this->app->make(SquareProvider::class, ['context' => new ProviderContext('Square', new ProviderSettings([]), new MemoryProviderStore)]);

        $this->assertInstanceOf(PaymentProvider::class, $made);
        $this->assertInstanceOf(WebhookReceiver::class, $made);
        $this->assertContains(SquareApi::class, ProviderFolders::classesOf(SquareProvider::class));
        $this->assertContains(SquareReading::class, ProviderFolders::classesOf(SquareProvider::class));
    }
}
