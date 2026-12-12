<?php

declare(strict_types=1);

namespace Tests\Feature\ConfirmLink;

use App\Http\Controllers\ConfirmLink\RequestReauthenticationLink;
use App\Services\Admin\Reauthentications;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;
use Illuminate\Session\EncryptedStore;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\MemoryLogger;

/**
 * A reauthentication's emailed link passes through the frontend and leaves its secret nowhere (docs/design.md
 * LOG-3, SEC-59, the plan's list of what is never kept): opened right, refused, and with an answer the
 * client cannot read, which throws, the secret is in no log line, no exception as it is reported with its
 * trace, no session entry, no drawn page and no address the browser is sent to. One case runs with debug on.
 */
final class NothingSecretKeptTest extends PortalTestCase
{
    /** A link's secret, as it arrives in the landing's query. */
    private const string SECRET = 'theSecretOfAProofsLinkNeverKeptAnywhere0';

    /** The part of the secret a trace would show of a string argument. */
    private const string SECRET_START = 'theSecretOfAPro';

    private MemoryLogger $log;

    public function test_a_link_opened_right_leaves_its_secret_nowhere(): void
    {
        $this->signInAsMember();
        $reauthenticationId = A::id('theReauthentication');
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, ['id' => $reauthenticationId, 'etag' => '"rbb75d9112a97731101ac126338490a00"', 'action' => 'Change your profile.', 'records' => [], 'ways' => ['emailedLink'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => A::MOMENT]);
        $form = Request::create('/portal/profile', 'PATCH', ['preferredName' => 'Sam']);
        $form->setLaravelSession($this->app->make('session.store'));
        app(Reauthentications::class)->roundTrip(new ShownRefusal('reauthenticationNeeded', 'Prove it.'), 'updatePerson', ['personId' => $this->personId], $form);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.$reauthenticationId.'/links', 202);
        $this->post('/confirm/linkRequest', [RequestReauthenticationLink::REAUTHENTICATION_FIELD => $reauthenticationId])->assertOk();
        $this->api->respond('POST', '/api/v1/frontendReauthentications/openedLinks', 200, ['reauthenticationId' => $reauthenticationId, 'action' => 'Change your profile.', 'records' => []]);

        $landing = $this->get('/confirm/link?secret='.self::SECRET);
        $page = $this->get('/confirm/linkOpened')->assertOk();

        $this->assertNowhere($landing, $page);
    }

    public function test_a_link_refused_leaves_its_secret_nowhere(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/frontendReauthentications/openedLinks', 422, A::refusal('linkNotWorking', 'This link does not work.'));

        $landing = $this->get('/confirm/link?secret='.self::SECRET);
        $page = $this->get('/confirm/linkOpened')->assertStatus(422);

        $this->assertNowhere($landing, $page);
    }

    public function test_an_answer_that_cannot_be_read_is_reported_without_the_secret_and_draws_no_page_at_the_landing_with_debug_on(): void
    {
        config(['app.debug' => true]);
        $this->signInAsMember();
        $this->api->respondOutsideTheContract('POST', '/api/v1/frontendReauthentications/openedLinks', 200, ['unexpected' => true]);

        $landing = $this->get('/confirm/link?secret='.self::SECRET);
        $page = $this->get('/confirm/linkOpened');

        $landing->assertStatus(303);
        $page->assertStatus(502)->assertSee('The member system gave a response this page cannot read.');
        $reported = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => ($entry['context']['exception'] ?? null) instanceof \Throwable));
        $this->assertNotSame([], $reported, 'The failure was reported.');
        $this->assertNowhere($landing, $page);
    }

    /**
     * Assert the secret is in no answer given, no log line, no exception reported with its trace and
     * not in the browser's session entry.
     *
     * @param  TestResponse<Response>  ...$answers  The answers the browser was given.
     */
    private function assertNowhere(TestResponse ...$answers): void
    {
        foreach ($answers as $response) {
            $this->assertStringNotContainsString(self::SECRET, (string) $response->getContent());
            $this->assertStringNotContainsString(self::SECRET, (string) $response->headers->get('Location'));
        }
        foreach ($this->log->entries() as $entry) {
            $this->assertStringNotContainsString(self::SECRET, $entry['message']);
            foreach ($entry['context'] as $value) {
                $written = $value instanceof \Throwable ? self::reported($value) : (string) json_encode($value);
                $this->assertStringNotContainsString(self::SECRET, $written);
                $this->assertStringNotContainsString(self::SECRET_START, $written);
            }
        }
        $session = $this->app->make('session.store');
        $this->assertInstanceOf(EncryptedStore::class, $session);
        $entry = $session->getEncrypter()->decrypt((string) $session->getHandler()->read($session->getId()));
        $this->assertIsString($entry);
        $this->assertStringNotContainsString(self::SECRET, $entry);
        $this->assertStringNotContainsString(self::SECRET, (string) json_encode($session->all()));
    }

    /**
     * An exception as a report writes it: its message and its trace, and those of each it wraps.
     *
     * @param  \Throwable  $failure  The exception.
     */
    private static function reported(\Throwable $failure): string
    {
        $written = '';
        for ($at = $failure; $at !== null; $at = $at->getPrevious()) {
            $written .= $at->getMessage()."\n".$at->getTraceAsString()."\n".print_r($at->getTrace(), true);
        }

        return $written;
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }
}
