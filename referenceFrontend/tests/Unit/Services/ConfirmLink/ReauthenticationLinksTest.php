<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ConfirmLink;

use App\Services\ConfirmLink\ReauthenticationLinks;
use App\Support\ConfirmLink\LandingOutcome;
use App\Support\ConfirmLink\LinkLanding;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;

/**
 * What the browser's session keeps between the pages of a reauthentication given by an emailed link
 * (App\Services\ConfirmLink\ReauthenticationLinks): the last landing, which a newer one replaces.
 */
final class ReauthenticationLinksTest extends TestCase
{
    private Store $session;

    private ReauthenticationLinks $links;

    public function test_the_last_landing_is_kept_and_a_newer_one_replaces_it(): void
    {
        $this->assertNull($this->links->landing());

        $this->links->keepLanding(new LinkLanding(LandingOutcome::NotWorking));
        $this->links->keepLanding(new LinkLanding(LandingOutcome::Opened, 'personOne', 'proofOne', 'Do a thing.', ['A record']));

        $this->assertEquals(new LinkLanding(LandingOutcome::Opened, 'personOne', 'proofOne', 'Do a thing.', ['A record']), $this->links->landing());
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new Store('test', new ArraySessionHandler(10));
        $this->links = new ReauthenticationLinks($this->session);
    }
}
