<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ConfirmLink;

use App\Services\ConfirmLink\ProofLinks;
use App\Support\ConfirmLink\LandingOutcome;
use App\Support\ConfirmLink\LinkLanding;
use App\Support\ConfirmLink\LinkWaitingForm;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;

/**
 * What the browser's session keeps between the pages of a proof given by an emailed link
 * (App\Services\ConfirmLink\ProofLinks): the forms a link was sent for, offered only to the person who
 * asked and only for their own proof, a few at most; and the last landing, which a newer one replaces.
 */
final class ProofLinksTest extends TestCase
{
    private Store $session;

    private ProofLinks $links;

    public function test_a_form_waits_for_its_proof_for_the_person_who_asked(): void
    {
        $form = self::form('proofOne', 'personOne');
        $this->links->keepWaiting($form);

        $this->assertEquals($form, $this->links->waitingFor('proofOne', 'personOne'));
        $this->assertNull($this->links->waitingFor('proofOne', 'personTwo'));
        $this->assertNull($this->links->waitingFor('proofOne', null));
        $this->assertNull($this->links->waitingFor('proofTwo', 'personOne'));
    }

    public function test_a_newer_form_for_the_same_proof_replaces_the_older(): void
    {
        $this->links->keepWaiting(self::form('proofOne', 'personOne', 'oldState'));
        $this->links->keepWaiting(self::form('proofOne', 'personOne', 'newState'));

        $this->assertSame('newState', $this->links->waitingFor('proofOne', 'personOne')?->state);
    }

    public function test_a_few_forms_wait_at_most_and_the_oldest_is_forgotten_first(): void
    {
        for ($made = 0; $made <= ProofLinks::MOST_WAITING; $made++) {
            $this->links->keepWaiting(self::form('proof'.$made, 'personOne'));
        }

        $this->assertNull($this->links->waitingFor('proof0', 'personOne'));
        $this->assertNotNull($this->links->waitingFor('proof1', 'personOne'));
        $this->assertNotNull($this->links->waitingFor('proof'.ProofLinks::MOST_WAITING, 'personOne'));
        $waiting = $this->session->get(ProofLinks::WAITING_KEY);
        $this->assertIsArray($waiting);
        $this->assertCount(ProofLinks::MOST_WAITING, $waiting);
    }

    public function test_something_in_the_store_that_is_not_a_form_is_none(): void
    {
        $this->session->put(ProofLinks::WAITING_KEY, ['proofOne' => ['path' => '//elsewhere', 'personId' => 'personOne'], 'proofTwo' => 'text']);

        $this->assertNull($this->links->waitingFor('proofOne', 'personOne'));
        $this->assertNull($this->links->waitingFor('proofTwo', 'personOne'));
    }

    public function test_the_last_landing_is_kept_and_a_newer_one_replaces_it(): void
    {
        $this->assertNull($this->links->landing());

        $this->links->keepLanding(new LinkLanding(LandingOutcome::NotWorking));
        $this->links->keepLanding(new LinkLanding(LandingOutcome::Opened, 'personOne', 'proofOne', 'Do a thing.', ['A record']));

        $this->assertEquals(new LinkLanding(LandingOutcome::Opened, 'personOne', 'proofOne', 'Do a thing.', ['A record']), $this->links->landing());
    }

    /**
     * A kept form.
     *
     * @param  string  $proofId  The proof the link gives.
     * @param  string  $personId  Who asked.
     * @param  string  $state  The state it waits under.
     */
    private static function form(string $proofId, string $personId, string $state = 'aState'): LinkWaitingForm
    {
        return new LinkWaitingForm($proofId, $state, 'POST', '/portal/profile', $personId);
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new Store('test', new ArraySessionHandler(10));
        $this->links = new ProofLinks($this->session);
    }
}
