<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\FreshProofs;
use App\Services\Api\RefusalsForPeople;
use App\Services\SignIn\SignedInSession;
use App\Support\FrontendWiring;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeApiTransport;
use Tests\Support\FakeAuthorizationServer;
use Tests\Support\FixedClock;
use Tests\Support\FixedRandomSource;
use Tests\Support\MemoryLogger;
use Tests\Support\MemorySignInStore;

final class FormOutcomeTest extends TestCase
{
    private Store $session;

    #[\Override]
    protected function setUp(): void
    {
        $this->session = new Store('sample', new ArraySessionHandler(10));
    }

    public function test_a_form_that_needs_a_proof_is_sent_to_give_one(): void
    {
        $transport = new FakeApiTransport([[201, self::asked()]]);

        $answer = $this->outcome($transport)->refused($this->form(), self::proofNeeded(), 'sampleOperation', 'sampleForm', '/form', ['recordId' => 'R']);

        $this->assertStringStartsWith('https://frontend.mh.test/freshProof/prove?state=', $answer->getTargetUrl());
        $this->assertCount(1, $transport->calls);
    }

    public function test_a_form_sent_again_after_a_proof_and_still_asked_for_one_shows_the_refusal_and_is_not_sent_round_again(): void
    {
        $transport = new FakeApiTransport;

        $answer = $this->outcome($transport)->refused($this->form(resumed: true), self::proofNeeded(), 'sampleOperation', 'sampleForm', '/form', ['recordId' => 'R']);

        $this->assertSame('/form', $answer->getTargetUrl());
        $shown = $this->session->get(AdminFeedback::REFUSAL);
        // A flash is read by the next request; this one reads it where it was put.
        $this->assertIsArray($shown);
        $this->assertSame(['sampleForm', 'freshProofNeeded'], [$shown['form'] ?? null, $shown['code'] ?? null]);
        $this->assertSame([], $transport->calls, 'No other proof is asked for.');
    }

    /**
     * The service, over a session and an API of the test's own.
     *
     * @param  FakeApiTransport  $transport  The API.
     */
    private function outcome(FakeApiTransport $transport): FormOutcome
    {
        $routes = new RouteCollection;
        $routes->add((new Route(['GET'], '/freshProof/return', []))->name('freshProof.return'));
        $routes->add((new Route(['GET'], '/freshProof/prove', []))->name('freshProof.show'));
        $routes->refreshNameLookups();
        $urls = new UrlGenerator($routes, Request::create('https://frontend.mh.test/admin'));
        $api = new ApiClient($transport);
        $clock = new FixedClock(CarbonImmutable::now());
        $person = new CurrentPerson($api, new SignedInSession(new MemorySignInStore, new FakeAuthorizationServer, $clock), new MemoryLogger);
        $wiring = new FrontendWiring('https://api.mh.test', 'https://server.mh.test', 'mhk_front', 'frontendClient', 'secret', 'https://source.mh.test', '');
        $proofs = new FreshProofs($api, $this->session, new FixedRandomSource, $urls, $clock, $person, $wiring, new RefusalsForPeople(new MemoryLogger));

        return new FormOutcome(new RefusalsForPeople(new MemoryLogger), $proofs, new AdminFeedback($this->session));
    }

    /**
     * The form, sent the first time or again after a proof.
     *
     * @param  bool  $resumed  Whether it is sent again after a proof.
     */
    private function form(bool $resumed = false): Request
    {
        $form = Request::create('https://frontend.mh.test/form', 'POST', ['a' => '1']);
        $form->setLaravelSession($this->session);
        $form->attributes->set(FreshProofs::RESUMED, $resumed);

        return $form;
    }

    /**
     * The API's refusal that a fresh proof is needed.
     */
    private static function proofNeeded(): Refusal
    {
        return Refusal::fromArray(['error' => ['code' => 'freshProofNeeded', 'message' => 'Prove it.', 'devMessage' => 'A fresh proof is needed.', 'fields' => []]]);
    }

    /**
     * The API's answer to a fresh proof asked for.
     */
    private static function asked(): string
    {
        return (string) json_encode(['id' => 'Proof0000000000000000001', 'proofAddress' => 'https://signin.mh.test/proof', 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 300)]);
    }
}
