<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Middleware;

use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * A page that the script which redraws parts reads for itself (a GET with MH-Target): where it draws
 * the dialog that confirms it is you, the script goes to it, so what this read found flashed (the
 * dialog that leads to setting up a second factor, the sentence that something was done) is kept for
 * that load; where it draws no such dialog, the read uses the flash as any page does.
 */
final class RespondToModalTargetTest extends TestCase
{
    /** A page as the shell draws it with the dialog that confirms it is you. */
    private const string WITH_DIALOG = '<main><dialog open class="mh-confirm" id="confirmDialog" data-mh-confirm data-testid="confirmDialog">Confirm it is you</dialog></main>';

    /**
     * A session read in the request after the one that flashed the sentence.
     */
    private static function flashedBefore(): Store
    {
        $session = new Store('test', new ArraySessionHandler(10));
        $session->start();
        $session->flash(AdminFeedback::DONE, 'The membership was assigned.');
        $session->ageFlashData();

        return $session;
    }

    /**
     * The page read with the header, answered as given; the session then aged as at the end of the request.
     *
     * @param  Store  $session  The session.
     * @param  string  $page  What the page draws.
     */
    private static function readFor(Store $session, string $page): void
    {
        $request = Request::create('/admin/people/OtherOtherOtherOther01', 'GET', [], [], [], ['HTTP_MH_TARGET' => 'memberships']);
        $request->setLaravelSession($session);
        (new RespondToModal)->handle($request, static fn (): Response => new Response($page, 200, ['Content-Type' => 'text/html']));
        $session->ageFlashData();
    }

    public function test_a_read_of_a_page_with_the_dialog_keeps_the_flash_for_the_load_that_follows(): void
    {
        $session = self::flashedBefore();

        self::readFor($session, self::WITH_DIALOG);

        $this->assertSame('The membership was assigned.', $session->get(AdminFeedback::DONE));
    }

    public function test_a_read_of_a_page_without_the_dialog_uses_the_flash_up(): void
    {
        $session = self::flashedBefore();

        self::readFor($session, '<main><p>The person.</p></main>');

        $this->assertNull($session->get(AdminFeedback::DONE));
    }
}
