<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\ApiClient\ApiClient;
use App\Contracts\ProvenAction;
use App\Services\Admin\FreshProofs;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeApiTransport;
use Tests\Support\FixedClock;
use Tests\Support\FixedRandomSource;
use Tests\Support\MemoryLogger;

final class SystemScreenAnswersTest extends TestCase
{
    private Store $session;

    /** @var list<string|ShownRefusal> What the sample action answers, in turn. */
    private array $outcomes = [];

    /** @var list<array<string, mixed>> The data the sample action was given, in turn. */
    private array $performed = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->session = new Store('sample', new ArraySessionHandler(10));
    }

    public function test_an_action_done_goes_on_to_its_page_with_the_sentence(): void
    {
        $this->outcomes = ['It is done.'];

        $answer = $this->answers()->carryOut($this->action(), self::form(), 'sampleOperation', [], ['a' => 1], ['a' => '1'], '/form', '/done');

        $this->assertSame('/done', $answer->getTargetUrl());
        $this->assertSame([['a' => 1]], $this->performed);
        $this->assertSame('It is done.', $this->answers()->done());
        $this->assertNull($this->answers()->refusal());
    }

    public function test_a_refused_action_goes_back_to_its_form_with_the_refusal_and_what_was_typed(): void
    {
        $this->outcomes = [new ShownRefusal('malformed', 'Check it.', ['a' => 'Not this.'])];

        $answer = $this->answers()->carryOut($this->action(), self::form(), 'sampleOperation', [], ['a' => 1], ['a' => '1'], '/form', '/done');

        $this->assertSame('/form', $answer->getTargetUrl());
        $this->assertEquals(new ShownRefusal('malformed', 'Check it.', ['a' => 'Not this.']), $this->answers()->refusal());
        $this->assertSame(['a' => '1'], $this->session->get('_flash.new') === null ? null : $this->session->get('_old_input'));
    }

    public function test_an_action_that_needs_a_proof_is_sent_to_the_proof_page_and_finished_when_sent_again(): void
    {
        $this->outcomes = [new ShownRefusal('freshProofNeeded', 'Prove it.'), 'It is done.'];
        $transport = new FakeApiTransport([[201, self::asked()]]);

        $answer = $this->answers($transport)->carryOut($this->action(), self::form(), 'sampleOperation', ['recordId' => 'R'], ['a' => 1], [], '/form', '/done');

        $this->assertStringStartsWith('https://frontend.mh.test/freshProof/prove?state=', $answer->getTargetUrl());
        $waiting = $this->session->get(FreshProofs::SESSION_KEY);
        $this->assertIsArray($waiting);
        $this->assertCount(1, $waiting);
        $this->assertSame('/done', $this->answers()->carryOut($this->action(), self::form(resumed: true), 'sampleOperation', ['recordId' => 'R'], ['a' => 1], [], '/form', '/done')->getTargetUrl());
        $this->assertSame([['a' => 1], ['a' => 1]], $this->performed);
    }

    public function test_an_action_still_asking_for_a_proof_after_one_was_given_is_refused_and_not_sent_round_again(): void
    {
        $this->outcomes = [new ShownRefusal('freshProofNeeded', 'Prove it.')];
        $transport = new FakeApiTransport;

        $answer = $this->answers($transport)->carryOut($this->action(), self::form(resumed: true), 'sampleOperation', [], ['a' => 1], [], '/form', '/done');

        $this->assertSame('/form', $answer->getTargetUrl());
        $this->assertSame('freshProofNeeded', $this->answers()->refusal()?->code);
        $this->assertSame([], $transport->calls);
    }

    public function test_a_page_that_asks_for_a_proof_keeps_its_query_to_be_opened_again_after_it(): void
    {
        $transport = new FakeApiTransport([[201, self::asked()]]);

        $answer = $this->answers($transport)->proofForPage('listLogEntries', [], Request::create('https://frontend.mh.test/admin/log?level=error'));

        $this->assertInstanceOf(RedirectResponse::class, $answer);
        $this->assertStringStartsWith('https://frontend.mh.test/freshProof/prove?state=', $answer->getTargetUrl());
        $waiting = $this->session->get(FreshProofs::SESSION_KEY);
        $this->assertIsArray($waiting);
        $kept = array_values($waiting)[0];
        $this->assertIsArray($kept);
        $this->assertSame(['GET', '/admin/log', ['level' => 'error']], [$kept['method'], $kept['path'], $kept['input']]);
        $this->assertSame([], $this->performed);
    }

    /**
     * Each refusal code and the status of the page that shows it.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    public static function statuses(): array
    {
        return [
            'no credential' => ['noCredential', 401],
            'a missing permission' => ['permissionMissing', 403],
            'a fresh proof' => ['freshProofNeeded', 403],
            'not found' => ['notFound', 404],
            'malformed' => ['malformed', 400],
            'over a limit' => ['overLimit', 429],
            'unavailable' => ['unavailable', 503],
            'a rule' => ['notSchedulable', 422],
            'a code this frontend does not know' => ['somethingNew', 422],
        ];
    }

    /**
     * @param  string  $code  The refusal's code.
     * @param  int  $status  The page's status.
     */
    #[DataProvider('statuses')]
    public function test_a_page_showing_a_refusal_answers_with_the_status_that_fits(string $code, int $status): void
    {
        $this->assertSame($status, SystemScreenAnswers::status(new ShownRefusal($code, 'Refused.')));
    }

    /**
     * The service, with the sample action added.
     *
     * @param  ?FakeApiTransport  $transport  The API; one that answers nothing when null.
     */
    private function answers(?FakeApiTransport $transport = null): SystemScreenAnswers
    {
        $routes = new RouteCollection;
        $routes->add((new Route(['GET'], '/freshProof/return', []))->name('freshProof.return'));
        $routes->add((new Route(['GET'], '/freshProof/prove', []))->name('freshProof.show'));
        $routes->refreshNameLookups();
        $urls = new UrlGenerator($routes, Request::create('https://frontend.mh.test/admin'));
        $proofs = new FreshProofs(new ApiClient($transport ?? new FakeApiTransport), $this->session, new FixedRandomSource, $urls, new FixedClock(CarbonImmutable::now()));

        return new SystemScreenAnswers($proofs, new RefusalsForPeople(new MemoryLogger), $urls, $this->session);
    }

    /**
     * The form the sample action is sent from.
     *
     * @param  bool  $resumed  Whether it is the form sent again after a proof.
     */
    private static function form(bool $resumed = false): Request
    {
        $form = Request::create('https://frontend.mh.test/form', 'POST', ['a' => '1']);
        $form->attributes->set(FreshProofs::RESUMED, $resumed);

        return $form;
    }

    /**
     * The sample action: it records its data and answers the next outcome.
     */
    private function action(): ProvenAction
    {
        $test = $this;

        return new class($test) implements ProvenAction
        {
            /**
             * @param  SystemScreenAnswersTest  $test  The test, which keeps what it answers.
             */
            public function __construct(private readonly SystemScreenAnswersTest $test) {}

            /**
             * Record the data and answer the next outcome.
             *
             * @param  array<string, mixed>  $data  The data.
             */
            #[\Override]
            public function perform(array $data): string|ShownRefusal
            {
                return $this->test->performed($data);
            }
        };
    }

    /**
     * Record what the sample action was given and answer its next outcome.
     *
     * @param  array<string, mixed>  $data  The data.
     */
    public function performed(array $data): string|ShownRefusal
    {
        $this->performed[] = $data;

        return array_shift($this->outcomes) ?? throw new \LogicException('The sample action was performed more often than the test said.');
    }

    /**
     * The API's answer to requestFreshProof.
     */
    private static function asked(): string
    {
        return (string) json_encode(['id' => 'Proof0000000000000000001', 'proofAddress' => 'https://signin.mh.test/proof', 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 300)]);
    }
}
