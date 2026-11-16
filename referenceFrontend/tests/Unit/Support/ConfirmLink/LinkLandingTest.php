<?php

declare(strict_types=1);

namespace Tests\Unit\Support\ConfirmLink;

use App\ApiClient\OpenedReauthenticationLink;
use App\Support\Api\ShownRefusal;
use App\Support\ConfirmLink\LandingOutcome;
use App\Support\ConfirmLink\LinkLanding;
use PHPUnit\Framework\TestCase;

/**
 * A link's landing as the session keeps it (App\Support\ConfirmLink\LinkLanding): read back as it was
 * kept, and none for an opened link with no reauthentication or no person, or a refusal with no words.
 */
final class LinkLandingTest extends TestCase
{
    public function test_an_opened_link_is_read_back_with_what_the_api_answered(): void
    {
        $landing = LinkLanding::opened(new OpenedReauthenticationLink('proofOne', 'Do a thing.', ['A record']), 'personOne');

        $this->assertEquals($landing, LinkLanding::fromStored($landing->toArray()));
        $this->assertSame(LandingOutcome::Opened, $landing->outcome);
        $this->assertSame('proofOne', $landing->reauthenticationId);
        $this->assertSame(['A record'], $landing->records);
    }

    public function test_a_refused_landing_is_read_back_with_the_apis_words(): void
    {
        $landing = new LinkLanding(LandingOutcome::Refused, refusal: new ShownRefusal('overLimit', 'Wait and try again.', ['secret' => 'Too long.']));

        $this->assertEquals($landing, LinkLanding::fromStored($landing->toArray()));
    }

    public function test_what_is_not_a_landing_is_none(): void
    {
        $opened = LinkLanding::opened(new OpenedReauthenticationLink('proofOne', 'Do a thing.', []), 'personOne')->toArray();

        $this->assertNull(LinkLanding::fromStored(['outcome' => 'somethingElse']));
        $this->assertNull(LinkLanding::fromStored(['reauthenticationId' => null] + $opened));
        $this->assertNull(LinkLanding::fromStored(['personId' => null] + $opened));
        $this->assertNull(LinkLanding::fromStored(['outcome' => LandingOutcome::Refused->value, 'refusal' => null]));
        $this->assertNull(LinkLanding::fromStored(['outcome' => LandingOutcome::Refused->value, 'refusal' => ['code' => 'overLimit']]));
        $this->assertEquals(new LinkLanding(LandingOutcome::Elsewhere), LinkLanding::fromStored(['outcome' => 'elsewhere']));
    }
}
