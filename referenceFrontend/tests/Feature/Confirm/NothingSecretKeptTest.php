<?php

declare(strict_types=1);

namespace Tests\Feature\Confirm;

use App\ApiClient\ApiTransport;
use App\ApiClient\PermissionKey;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\Reauthentications;
use Illuminate\Http\Client\Response;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Tests\Feature\Admin\AdminTestCase;
use Tests\Support\AnswersTogetherInTurn;
use Tests\Support\MemoryLogger;
use Tests\Support\ScriptedApi;

/**
 * The answers of the dialog that confirms it is you are never kept (docs/design.md LOG-3, SEC-19, D200):
 * a code, a recovery code, a password and the password in use are passed on to the server in the body of
 * one call and are in no log, no session entry, no page drawn after, and no exception as reported, with
 * the development machine's debug pages on, whether the answer was taken, refused, or met a failure,
 * and whether the form was sent from its page or from a modal (App\Http\Middleware\AnswerModal).
 */
final class NothingSecretKeptTest extends AdminTestCase
{
    private const string SUSPENSION = '/api/v1/people/'.self::OTHER.'/suspend';

    private const string ACTION = '/admin/people/'.self::OTHER.'/suspension';

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string ANSWERS = '/api/v1/frontendReauthentications/ProofProofProofProof01/answers';

    /** @var list<string> The answers a test sends, each its own. */
    private const array SECRETS = ['CodeRefused4242', 'PasswordInUse7373', 'CodeTaken5151'];

    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        config(['app.debug' => true]);
        $this->holding(PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));
        $this->api->answer('POST', self::SUSPENSION, 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->always('POST', '/api/v1/frontendReauthentications', 200, [
            'id' => 'ProofProofProofProof01',
            'etag' => '"r2ccfab08fd76679a5c751554069fdbbb"', 'action' => 'Suspend a person.', 'records' => [], 'ways' => ['authenticatorCode'],
            'passwordInUse' => true, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes'),
        ]);
    }

    public function test_an_answer_refused_and_then_taken_is_kept_nowhere(): void
    {
        $this->api->answer('POST', self::ANSWERS, 400, self::refusal('malformed', 'That did not work.', ['answer' => 'That code is not right.']));
        $this->api->answer('POST', self::ANSWERS, 204);
        $this->api->answer('POST', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG]);
        $state = $this->state();

        $pages = [
            $this->from(self::PAGE)->post(self::ACTION, $this->answer($state, self::SECRETS[0])),
            $this->get(self::PAGE),
            $this->from(self::PAGE)->post(self::ACTION, $this->answer($state, self::SECRETS[2])),
            $this->get(self::PAGE),
        ];

        $this->assertSame([self::SECRETS[0], self::SECRETS[2]], array_column(array_column($this->api->callsTo('POST', self::ANSWERS), 'body'), 'answer'), 'Each answer went to the server once.');
        $this->assertKeptNowhere($pages);
    }

    public function test_a_form_sent_from_a_modal_that_asks_a_reauthentication_keeps_its_answer_nowhere(): void
    {
        $this->api->answer('POST', self::ANSWERS, 204);
        $this->api->answer('POST', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $fromModal = $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG], [AnswerModal::HEADER => '1']);
        $fromModal->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::PAGE);
        $state = $this->state();

        $pages = [
            $fromModal,
            $this->get(self::PAGE),
            $this->from(self::PAGE)->post(self::ACTION, $this->answer($state, self::SECRETS[2])),
            $this->get(self::PAGE),
        ];

        $this->assertSame([self::SECRETS[2]], array_column(array_column($this->api->callsTo('POST', self::ANSWERS), 'body'), 'answer'));
        $this->assertKeptNowhere($pages);
    }

    public function test_an_answer_that_meets_a_failure_is_drawn_as_the_plain_error_page_and_the_form_can_be_answered_again(): void
    {
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG]);
        $state = $this->state();
        $scripted = $this->api;
        $this->app->instance(ApiTransport::class, new class($scripted) implements ApiTransport
        {
            use AnswersTogetherInTurn;

            /**
             * @param  ScriptedApi  $scripted  The API as the test scripts it, for every call but the answer.
             */
            public function __construct(private readonly ScriptedApi $scripted) {}

            /**
             * Fail the answer's call, and pass every other on.
             *
             * @param  string  $method  The HTTP method.
             * @param  string  $path  The path.
             * @param  array<string, string>  $query  The query.
             * @param  array<string, mixed>|string|null  $body  The body.
             * @param  array<string, string>  $headers  The headers.
             *
             * @throws \RuntimeException For the answer's call.
             */
            #[\Override]
            public function send(string $method, string $path, array $query, #[\SensitiveParameter] array|string|null $body, array $headers): Response
            {
                if ($path === '/api/v1/frontendReauthentications/ProofProofProofProof01/answers') {
                    throw new \RuntimeException('The connection to the API broke.');
                }

                return $this->scripted->send($method, $path, $query, $body, $headers);
            }
        });

        $failed = $this->from(self::PAGE)->post(self::ACTION, $this->answer($state, self::SECRETS[0]));

        $failed->assertStatus(500)->assertDontSee('RuntimeException')->assertDontSee('The connection to the API broke.');
        $this->assertFalse(app(Reauthentications::class)->wasSent($state), 'A failure leaves the form to be answered again.');
        $this->assertIsArray(session(Reauthentications::SESSION_KEY.'.'.$state));
        $this->assertKeptNowhere([$failed]);
    }

    /**
     * Assert that no answer sent is in the log, the session's entry or any page drawn.
     *
     * @param  list<TestResponse<\Symfony\Component\HttpFoundation\Response>>  $pages  The pages drawn.
     */
    private function assertKeptNowhere(array $pages): void
    {
        $kept = serialize($this->app['session.store']->all()).json_encode($this->log->entries());
        foreach ($pages as $page) {
            $kept .= (string) $page->getContent();
        }
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $kept);
        }
        $this->assertStringNotContainsString('Left the door propped open.', json_encode($this->log->entries()) ?: '', 'What the form held is not logged either.');
    }

    /**
     * The dialog's answer, with the password in use the reauthentication asks beside the code.
     *
     * @param  string  $state  The state.
     * @param  string  $code  The code.
     * @return array<string, string>
     */
    private function answer(string $state, string $code): array
    {
        return [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => $code, Reauthentications::PASSWORD_IN_USE_FIELD => self::SECRETS[1]];
    }

    /**
     * The state of the dialog kept for the next page.
     */
    private function state(): string
    {
        $state = session(Reauthentications::DIALOG_KEY.'.state');
        $this->assertIsString($state);

        return $state;
    }
}
