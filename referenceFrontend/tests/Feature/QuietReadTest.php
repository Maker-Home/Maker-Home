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
 * A quiet read, the GET a part of a page sends to read itself again (public/assets/parts.js, the header
 * MH-Read-Again), uses up nothing that was flashed and writes nothing of the session
 * (App\Http\Middleware\StartBrowserSession): so the done line a press flashed is still there for the
 * press's own read after it, also where the read writes something at once (a renewal of the token), a
 * value another request wrote while it ran is still there after it, and the session's life is not made
 * longer by it. The pages are signed-in pages, where a part can be reading; on a page that asks no
 * sign-in the header is not heeded. Without the header a read is as every page's. Each request is read
 * from the session store as another PHP worker would read it.
 */
final class QuietReadTest extends TestCase
{
    /** The session's cookie. */
    private const string COOKIE = '__Host-mhSession';

    public function test_a_quiet_read_leaves_what_a_press_flashed_for_the_next_page(): void
    {
        $id = $this->aPressFlashed();

        $this->read($id, quiet: true)->assertSee('Saved.');
        $this->read($id)->assertSee('Saved.');
        $this->read($id)->assertSee('Nothing flashed.');
    }

    public function test_what_a_quiet_read_writes_at_once_keeps_what_was_flashed_for_the_next_page(): void
    {
        $id = $this->aPressFlashed();
        Route::middleware(['web', RequireSignIn::ALIAS])->get('/aReadThatRenews', function (): string {
            $session = $this->stored();
            $session->put('renewed', 'at once');
            SessionSignInStore::writeNow($session);

            return 'Renewed.';
        });

        $this->asANewProcess()->withCookie(self::COOKIE, $id)->get('/aReadThatRenews', [StartBrowserSession::QUIET_READ_HEADER => 'aPart'])->assertOk();

        $this->read($id)->assertSee('Saved.');
        $after = $this->storeAt($id);
        $after->start();
        $this->assertSame('at once', $after->get('renewed'));
    }

    public function test_the_header_on_a_page_that_asks_no_sign_in_is_an_ordinary_read(): void
    {
        $id = $this->aPressFlashed();
        Route::middleware('web')->get('/aPublicPage', static fn (Request $request): string => (string) ($request->session()->get(AdminFeedback::DONE) ?? 'Nothing flashed.'));

        $this->asANewProcess()->withCookie(self::COOKIE, $id)->get('/aPublicPage', [StartBrowserSession::QUIET_READ_HEADER => 'aPart'])->assertSee('Saved.');
        $this->read($id)->assertSee('Nothing flashed.');
    }

    public function test_without_the_header_a_read_uses_up_what_was_flashed(): void
    {
        $id = $this->aPressFlashed();

        $this->read($id)->assertSee('Saved.');
        $this->read($id)->assertSee('Nothing flashed.');
    }

    public function test_a_quiet_read_writes_nothing_over_what_another_request_wrote_while_it_ran(): void
    {
        $id = $this->aPressFlashed();
        Route::middleware(['web', RequireSignIn::ALIAS])->get('/aReadWhileAnotherWrites', function (): string {
            $this->stored()->put('written', 'by another request');
            $other = $this->storeAt($this->stored()->getId());
            $other->start();
            $other->put('meanwhile', 'by another request');
            $other->save();

            return 'Read.';
        });

        $this->asANewProcess()->withCookie(self::COOKIE, $id)->get('/aReadWhileAnotherWrites', [StartBrowserSession::QUIET_READ_HEADER => 'aPart'])->assertOk();
        $after = $this->storeAt($id);
        $after->start();
        $this->assertSame('by another request', $after->get('meanwhile'));
        $this->assertNull($after->get('written'), 'What the quiet read put is not written.');

        $this->asANewProcess()->withCookie(self::COOKIE, $id)->get('/aReadWhileAnotherWrites')->assertOk();
        $last = $this->storeAt($id);
        $last->start();
        $this->assertSame('by another request', $last->get('written'), 'Without the header the request is written as it ends.');
    }

    public function test_a_quiet_read_does_not_make_the_sessions_life_longer_and_a_page_load_does(): void
    {
        $id = $this->aPressFlashed();
        $file = config('session.files').'/'.$id;
        $this->assertFileExists($file);
        $anHourAgo = time() - 3600;
        touch($file, $anHourAgo);
        clearstatcache();

        $this->read($id, quiet: true)->assertSee('Saved.');
        clearstatcache();
        $this->assertSame($anHourAgo, filemtime($file), 'The session ends when it would have without the read.');

        $this->read($id)->assertSee('Saved.');
        clearstatcache();
        $this->assertGreaterThan($anHourAgo, filemtime($file), 'A page load keeps the session alive.');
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
     * Read the part's page as another PHP worker would, quietly or as a page load.
     *
     * @param  string  $id  The session id the browser's cookie names.
     * @param  bool  $quiet  Whether it is sent with the header of a quiet read.
     * @return TestResponse<Response>
     */
    private function read(string $id, bool $quiet = false): TestResponse
    {
        return $this->asANewProcess()->withCookie(self::COOKIE, $id)
            ->get('/aPartReadAgain', $quiet ? [StartBrowserSession::QUIET_READ_HEADER => 'aPart'] : [])->assertOk();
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
