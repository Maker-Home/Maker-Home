<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\PublishedSessionListing;
use App\Contracts\Capabilities\SessionListingDate;
use App\Contracts\Capabilities\SessionListingRequest;
use App\Contracts\Capabilities\SessionPublisherInterface;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Sessions\SessionRegistration;
use App\Support\Refusal;
use Tests\Support\Integrations\Conformance\SessionPublisherInterfaceConformance;
use Tests\Support\Integrations\FakeSessionPublisherPlugin;

/**
 * The fake session publisher passes its contract's conformance suite (docs/design.md INT-5, EVT-13), and
 * keeps what it was handed: a post asked again with its key is the first one, a change and a cancellation
 * are held, and a listing it never posted is not found.
 */
final class FakeSessionPublisherPluginTest extends SessionPublisherInterfaceConformance
{
    /**
     * A fresh fake publisher.
     */
    #[\Override]
    protected function publisher(): SessionPublisherInterface
    {
        return new FakeSessionPublisherPlugin;
    }

    public function test_a_post_asked_again_with_its_key_is_the_first_one(): void
    {
        $fake = new FakeSessionPublisherPlugin;

        $first = $fake->publish($this->sample('key-one', 'First'));
        $again = $fake->publish($this->sample('key-one', 'First'));

        $this->assertEquals($first, $again);
        $this->assertSame(1, $fake->count());
    }

    public function test_a_change_and_a_cancellation_are_held_and_an_unknown_listing_is_not_found(): void
    {
        $fake = new FakeSessionPublisherPlugin;
        $posted = $fake->publish($this->sample('key-two', 'Before'));
        $this->assertInstanceOf(PublishedSessionListing::class, $posted);

        $fake->update($posted->externalId, $this->sample('key-two-change', 'After'));
        $this->assertSame('After', $fake->listing($posted->externalId)?->title);
        $this->assertFalse($fake->isCanceled($posted->externalId));
        $fake->unpublish($posted->externalId, $this->sample('key-two-cancel', 'After'));
        $missing = $fake->update('listing-nowhere', $this->sample('key-three', 'Nowhere'));

        $this->assertTrue($fake->isCanceled($posted->externalId));
        $this->assertInstanceOf(Refusal::class, $missing);
        $this->assertSame(RefusalCode::NotFound, $missing->code);
    }

    /**
     * A listing of one date.
     *
     * @param  string  $key  Its idempotency key.
     * @param  string  $title  Its title.
     */
    private function sample(string $key, string $title): SessionListingRequest
    {
        $startsAt = $this->now()->modify('+1 day');

        return new SessionListingRequest($key, $title, 'Text.', 'https://members.example.org/sessions/'.$key, [new SessionListingDate($startsAt, $startsAt->modify('+1 hour'))], 'Online', SessionRegistration::Here);
    }
}
