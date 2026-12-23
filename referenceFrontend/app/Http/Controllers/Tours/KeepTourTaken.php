<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tours;

use App\Enums\PageReason;
use App\Services\Tours\ToursTaken;
use App\Support\Admin\RespondsWith;
use App\Support\Tours\DeclaredTours;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /tours/taken`: keep, with the signed-in person, that they took a guided tour, as JSON `{"name": <a tour's
 * name>, "version": <its version>}` and nothing else (POR-21, API-27).
 *
 * It is sent as a tour starts, as Not now is pressed, and once where the browser's own note is higher than what the
 * person's app data says. It sends `changeAppData` naming that one tour alone ({@see ToursTaken::keepTaken()}). A
 * name no tour of the frontend has, or a version that tour never had ({@see DeclaredTours}), is refused and sends
 * nothing. It answers nothing the page needs: 204 where the server kept it, and otherwise a status that says it did
 * not, the browser's note then standing in its place. Sent from the page's own origin, it passes the forgery check
 * by the browser's own mark.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class KeepTourTaken
{
    /** The field that names the tour. */
    public const string NAME_FIELD = 'name';

    /** The field that holds the version taken. */
    public const string VERSION_FIELD = 'version';

    /**
     * @param  ToursTaken  $tours  The person's tours taken, as the frontend keeps them.
     */
    public function __construct(
        private ToursTaken $tours,
    ) {}

    /**
     * Keep the tour as taken.
     *
     * @param  Request  $request  The request, with the tour's name and version in its JSON body.
     */
    public function __invoke(Request $request): Response
    {
        $body = $request->json()->all();
        $name = $body[self::NAME_FIELD] ?? null;
        $version = $body[self::VERSION_FIELD] ?? null;
        if (array_diff(array_keys($body), [self::NAME_FIELD, self::VERSION_FIELD]) !== [] || ! is_string($name) || ! is_int($version) || ! DeclaredTours::has($name, $version)) {
            return self::respond(422);
        }

        return self::respond($this->tours->keepTaken($name, $version) ? 204 : 502);
    }

    /**
     * An empty answer, never stored.
     */
    public static function respond(int $status): Response
    {
        return new Response('', $status, ['Cache-Control' => 'no-store']);
    }
}
