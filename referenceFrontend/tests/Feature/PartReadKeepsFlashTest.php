<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\RequireSignIn;
use App\Http\Middleware\StartBrowserSession;
use App\Services\Admin\AdminFeedback;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Illuminate\Http\Request;
use Illuminate\Session\EncryptedStore;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * A part's own read, the GET a part of a page sends to read itself again (public/assets/parts.js, the
 * header MH-Read-Again), uses up nothing that was flashed (App\Http\Middleware\StartBrowserSession): so
 * the done line a press flashed is still there for the press's own read after it, also where the read
 * writes something at once (a renewal of the token), and on a page that asks no sign-in as on one that
 * does. Otherwise it is a request like any other: its session is written as it ends, and that makes the
 * session's life longer as a page load does. Without the header a read uses up what was flashed. Each
 * request is read from the session store as another PHP worker would read it.
 */
final class PartReadKeepsFlashTest extends TestCase
{
    /** The session's cookie. */
    private const string COOKIE = '__Host-mhSession';

    public function test_a_part_s_read_leaves_what_a_press_flashed_for_the_next_page(): void
    {
        $id = $this->aPressFlashed();

        $this->read($id, part: true)->assertSee('Saved.');
        $this->read($id)->assertSee('Saved.');
        $this->read($id)->assertSee('Nothing flashed.');
    }

    public function test_what_a_part_s_read_writes_at_once_keeps_what_was_flashed_for_the_next_page(): void
    {
        $id = $this->aPressFlashed();
        Route::middleware(['web', RequireSignIn::ALIAS])->get('/aReadThatRenews', function (): string {
            $session = $this->stored();
            $session->put('renewed', 'at once');
            SessionSignInStore::writeNow($session);

            return 'Renewed.';
        });

        $this->asANewProcess()->withCookie(self::COOKIE, $id)->get('/aReadThatRenews', [StartBrowserSession::READ_AGAIN_HEADER => 'aPart'])->assertOk();

        $this->read($id)->assertSee('Saved.');
        $after = $this->storeAt($id);
        $after->start();
        $this->assertSame('at once', $after->get('renewed'));
    }

    public function test_a_part_s_read_of_a_page_that_asks_no_sign_in_leaves_what_was_flashed_too(): void
    {
        $id = $this->aPressFlashed();
        Route::middleware('web')->get('/aPublicPage', static fn (Request $request): string => (string) ($request->session()->get(AdminFeedback::DONE) ?? 'Nothing flashed.'));

        $this->asANewProcess()->withCookie(self::COOKIE, $id)->get('/aPublicPage', [StartBrowserSession::READ_AGAIN_HEADER => 'aPart'])->assertSee('Saved.');
        $this->read($id)->assertSee('Saved.');
        $this->read($id)->assertSee('Nothing flashed.');
    }

    public function test_without_the_header_a_read_uses_up_what_was_flashed(): void
    {
        $id = $this->aPressFlashed();

        $this->read($id)->assertSee('Saved.');
        $this->read($id)->assertSee('Nothing flashed.');
    }

    public function test_a_part_s_read_is_written_as_it_ends_and_makes_the_session_s_life_longer_as_a_page_load_does(): void
    {
        $id = $this->aPressFlashed();
        Route::middleware(['web', RequireSignIn::ALIAS])->get('/aReadThatWrites', function (): string {
            $this->stored()->put('written', 'by the read');

            return 'Read.';
        });
        $file = config('session.files').'/'.$id;
        $this->assertFileExists($file);
        $anHourAgo = time() - 3600;
        touch($file, $anHourAgo);
        clearstatcache();

        $this->asANewProcess()->withCookie(self::COOKIE, $id)->get('/aReadThatWrites', [StartBrowserSession::READ_AGAIN_HEADER => 'aPart'])->assertOk();

        clearstatcache();
        $this->assertGreaterThan($anHourAgo, filemtime($file), 'The read keeps the session alive, as any request does.');
        $after = $this->storeAt($id);
        $after->start();
        $this->assertSame('by the read', $after->get('written'));
        $this->read($id)->assertSee('Saved.');
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['web', RequireSignIn::ALIAS])->get('/aPressAnswered', static function (Request $request): string {
            $request->session()->flash(AdminFeedback::DONE, 'Saved.');

            return 'Flashed.';
        });
        Route::middleware(['web', RequireSignIn::ALIAS])->get('/aPartReadAgain', static fn (Request $request): string => (string) ($request->session()->get(AdminFeedback::DONE) ?? 'Nothing flashed.'));
    }

    /**
     * A browser whose last request flashed the done line, as a press's does: its session id.
     */
    private function aPressFlashed(): string
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('aToken', 'aRenewal', time() + 3600))->toArray()]);
        $cookie = $this->get('/aPressAnswered')->assertOk()->getCookie(self::COOKIE);
        $this->assertNotNull($cookie);

        return (string) $cookie->getValue();
    }

    /**
     * Read the part's page as another PHP worker would, as the part's own read or as a page load.
     *
     * @param  string  $id  The session id the browser's cookie names.
     * @param  bool  $part  Whether it is sent with the header of a part's own read.
     * @return TestResponse<Response>
     */
    private function read(string $id, bool $part = false): TestResponse
    {
        return $this->asANewProcess()->withCookie(self::COOKIE, $id)
            ->get('/aPartReadAgain', $part ? [StartBrowserSession::READ_AGAIN_HEADER => 'aPart'] : [])->assertOk();
    }

    /**
     * The session the request under way holds.
     */
    private function stored(): EncryptedStore
    {
        $session = $this->app->make('session.store');
        $this->assertInstanceOf(EncryptedStore::class, $session);

        return $session;
    }

    /**
     * A second copy of a browser's session, on the same store, as another request would hold it.
     *
     * @param  string  $id  The session id.
     */
    private function storeAt(string $id): EncryptedStore
    {
        $session = $this->stored();

        return new EncryptedStore($session->getName(), $session->getHandler(), $session->getEncrypter(), $id);
    }

    /**
     * Forget the session the test has held in memory, so the next request reads the browser's session
     * from the store as another PHP worker would.
     */
    private function asANewProcess(): static
    {
        $this->app->make(SessionManager::class)->forgetDrivers();
        $this->app->forgetInstance('session.store');

        return $this;
    }
}
