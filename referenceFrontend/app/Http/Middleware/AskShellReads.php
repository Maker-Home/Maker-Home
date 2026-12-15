<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Portal\PortalSlots;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asks, for every page, the reads the shell draws that depend on nothing (docs/codingStandards.md, Pages:
 * a page that needs several answers asks for them at once): the organization, whose name, logo and time
 * zone the shell, the menus and every moment draw ({@see OrganizationTime::askForTheShell()}); and, on a
 * page that draws the portal's banners (the portal's, a session's public page, the kit's samples), what they
 * draw ({@see PortalSlots::bannerReaders()}), which needs the
 * person's id and so is asked the moment the read of who is calling is made ({@see CurrentPerson::whenRead()}).
 * On a page of the admin screens or the portal, whose shell reads who is calling, that read is made
 * first, alone, before the organization is first answered ({@see OrganizationTime::readsAfter()}),
 * so a page that reads nothing of its own still reads who is calling and then the rest of its shell.
 * Asking sends nothing: the reads wait in the request's pool and go in the page's first round, with the
 * page's own reads and after the read of who is calling, which a page makes first and alone. Where the
 * page sends no round of its own, they are sent together when the shell first needs one of them. A
 * request that answers a file, or a redirect, and draws no shell sends no round and reads nobody, so the
 * reads waiting cost it nothing.
 *
 * Only a GET or a HEAD asks: a request that writes asks for what it draws after its write.
 */
final readonly class AskShellReads
{
    /** The beginnings of the names of the routes whose pages draw who is calling: the admin screens and the portal, in their layouts. */
    private const array DRAW_WHO_IS_CALLING = ['admin.', 'portal.'];

    /** The beginnings of the names of the routes whose pages may draw the portal's banners: the portal, a session's public page for a person signed in, and the kit's samples of it. */
    private const array DRAW_BANNERS = ['portal.', 'kit.', 'sessions.'];

    /** The routes among those that draw nothing of the person, neither who is calling nor a banner: the badge page, which a phone keeps. */
    private const array DRAW_NOTHING_OF_THE_PERSON = ['portal.badge'];

    /**
     * @param  Container  $container  The request's instances of the shell's readers.
     */
    public function __construct(private Container $container) {}

    /**
     * Ask the shell's reads, then answer the request.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe()) {
            return $next($request);
        }
        $organization = $this->container->make(OrganizationTime::class);
        $organization->askForTheShell();
        $route = (string) $request->route()?->getName();
        if (in_array($route, self::DRAW_NOTHING_OF_THE_PERSON, true)) {
            return $next($request);
        }
        $person = $this->container->make(CurrentPerson::class);
        if (self::startsWithOne($route, self::DRAW_WHO_IS_CALLING)) {
            $organization->readsAfter($person->token(...));
        }
        if (self::startsWithOne($route, self::DRAW_BANNERS)) {
            $person->whenRead(function (): void {
                foreach ($this->container->make(PortalSlots::class)->bannerReaders() as $reader) {
                    $this->container->make($reader)->ask();
                }
            });
        }

        return $next($request);
    }

    /**
     * Whether a route's name begins with one of these.
     *
     * @param  string  $route  The route's name; empty for none.
     * @param  list<string>  $beginnings  The beginnings.
     */
    private static function startsWithOne(string $route, array $beginnings): bool
    {
        foreach ($beginnings as $beginning) {
            if (str_starts_with($route, $beginning)) {
                return true;
            }
        }

        return false;
    }
}
