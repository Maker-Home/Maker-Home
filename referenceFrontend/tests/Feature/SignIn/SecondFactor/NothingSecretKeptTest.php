<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn\SecondFactor;

use App\ApiClient\ApiTransport;
use Illuminate\Session\EncryptedStore;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\MemoryLogger;
use Tests\Support\ReportedFailures;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * A second factor typed on the step's page, or given by the browser's passkey call, passes through the
 * frontend and is kept nowhere (docs/design.md LOG-3, SEC-19, D199): not in the log, not in the
 * browser's session's entry, not on the page that answers, whether the server takes it, refuses it, or
 * answers outside its contract, debug on, with arguments kept in the failure's trace
 * ({@see ReportedFailures}).
 */
final class NothingSecretKeptTest extends TestCase
{
    /** The operation that begins the step. */
    private const string BEGIN = '/api/v1/frontendSignIns/secondFactorSteps';

    /** The operation that answers it. */
    private const string ANSWER = '/api/v1/frontendSignIns/secondFactorAnswers';

    private ScriptedApi $api;

    private MemoryLogger $log;

    /**
     * The answer typed or given for each way.
     *
     * @var array<string, string>
     */
    private const array ANSWERS = [
        'authenticatorCode' => '864209',
        'recoveryCode' => 'qpzm-wxnc-rtbv',
        'passkeyOrSecurityKey' => '{"id":"aCredentialNeverKept","response":{"signature":"aSignatureNeverKept"}}',
    ];

    /**
     * Each way. A test reads the way's answer from {@see ANSWERS} itself: handed to the test by the
     * runner, a short answer would stand in the runner's own call of the test, which a trace as text
     * shows, and be found there though the application kept it nowhere.
     *
     * @return array<string, array{0: string}>
     */
    public static function answers(): array
    {
        return [
            'a code from an app' => ['authenticatorCode'],
            'a recovery code' => ['recoveryCode'],
            'a passkey' => ['passkeyOrSecurityKey'],
        ];
    }

    #[DataProvider('answers')]
    public function test_a_right_answer_is_kept_nowhere(string $way): void
    {
        $answer = self::ANSWERS[$way];
        $this->api->respond('POST', self::ANSWER, 200, ['state' => 'signedIn']);

        $page = $this->post('/sign-in/second-factor', ['step' => 'signIn', 'way' => $way, 'answer' => $answer]);

        $page->assertRedirect('/sign-in/finish');
        $this->assertKeptNowhere($answer, $page);
    }

    #[DataProvider('answers')]
    public function test_a_refused_answer_is_kept_nowhere(string $way): void
    {
        $answer = self::ANSWERS[$way];
        $this->api->respond('POST', self::ANSWER, 400, A::refusal('invalidArgument', 'Check the fields marked.', ['answer' => 'That is not right. Try again.']));
        $this->api->respond('POST', self::BEGIN, 200, ['state' => 'secondFactorNeeded', 'ways' => ['authenticatorCode', 'recoveryCode'], 'passkeyOptions' => null, 'elsewhere' => false]);

        $page = $this->post('/sign-in/second-factor', ['step' => 'link', 'way' => $way, 'answer' => $answer]);

        $page->assertStatus(422)->assertSee('That is not right. Try again.');
        $this->assertKeptNowhere($answer, $page);
    }

    #[DataProvider('answers')]
    public function test_an_answer_the_server_meets_outside_its_contract_is_kept_nowhere_with_debug_on(string $way): void
    {
        $answer = self::ANSWERS[$way];
        config(['app.debug' => true]);
        $this->api->respondOutsideTheContract('POST', self::ANSWER, 200, ['notAState' => true]);

        $page = ReportedFailures::keepingArguments(fn (): TestResponse => $this->post('/sign-in/second-factor', ['step' => 'signIn', 'way' => $way, 'answer' => $answer]));

        $page->assertStatus(500)->assertSee('data-testid="errorPage"', false);
        $this->assertTrue(ReportedFailures::keptArguments($this->log->entries()), 'The trace keeps the arguments of the calls.');
        $this->assertNotSame([], $this->log->entries());
        $this->assertKeptNowhere($answer, $page);
    }

    /**
     * The value is in none of the places a secret could be kept: the page, the log with every
     * exception's trace and the arguments of the application's calls in it, and the browser's session's
     * entry as it was stored.
     *
     * @param  string  $secret  The value sent.
     * @param  TestResponse<Response>  $page  The answer drawn.
     */
    private function assertKeptNowhere(string $secret, TestResponse $page): void
    {
        $this->assertStringNotContainsString($secret, (string) $page->getContent());
        $this->assertStringNotContainsString($secret, (string) json_encode($page->headers->all()));
        $this->assertStringNotContainsString($secret, $this->logged());
        $this->assertStringNotContainsString($secret, $this->storedEntry());
        $this->assertSame($secret, $this->api->callsTo('POST', self::ANSWER)[0]['body']['answer'] ?? null);
    }

    /**
     * Every entry of the log as text, an exception with its message, its trace and the arguments of the
     * application's calls in it.
     */
    private function logged(): string
    {
        $text = '';
        foreach ($this->log->entries() as $entry) {
            $text .= $entry['message'].json_encode($entry['context'], JSON_PARTIAL_OUTPUT_ON_ERROR);
            foreach ($entry['context'] as $value) {
                for ($failure = $value; $failure instanceof \Throwable; $failure = $failure->getPrevious()) {
                    $text .= $failure->getMessage().$failure->getTraceAsString().ReportedFailures::argumentsOf($failure);
                }
            }
        }

        return $text;
    }

    /**
     * The browser's session's entry as it was written to the session store, decrypted.
     */
    private function storedEntry(): string
    {
        $session = $this->app->make('session.store');
        $this->assertInstanceOf(EncryptedStore::class, $session);
        $entry = $session->getEncrypter()->decrypt((string) $session->getHandler()->read($session->getId()));
        $this->assertIsString($entry);

        return $entry;
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = (new ScriptedApi)->always('GET', '/api/v1/organization', 200, A::organization());
        $this->app->instance(ApiTransport::class, $this->api);
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }
}
