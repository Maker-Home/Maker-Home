<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Checkout\ChallengePages;
use App\Services\Checkout\CheckoutPageHosts;
use App\Support\Admin\ApiDocumentationPage;
use App\Support\SecretFields;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The content security policy on every answer the frontend gives, error pages included (docs/design.md
 * SEC-18, SEC-19).
 *
 * Everything comes from the frontend's own origin: no inline script, no `style` attribute and no
 * `<style>` element, no other host. The kit's stylesheet draws some small pictures as `data:` images,
 * so images may be those too. The Feedback widget shows the screenshot and the recording a person is about
 * to send from the browser's own memory, so a picture and a video may be `blob:` too, as the widget's
 * documentation asks, and nothing looser (docs/design.md ADM-19). A form posts only to the frontend itself, the sign-in form included: the
 * browser is never sent to the server. No page may be framed. A checkout page, under `/checkout`,
 * adds the outside hosts its payment plugin names, each under its directive, to its own answer alone
 * ({@see CheckoutPageHosts}): no other page can. A public paying page that draws the check public checkout
 * asks adds the host of the check's script for scripts and frames, to that answer alone
 * ({@see ChallengePages}). The admin's API documentation page alone allows the
 * style elements its viewer writes ({@see ApiDocumentationPage}).
 * A file served as an attachment that must run nothing, a version's PDF
 * (App\Http\Controllers\Public\Documents\ShowVersionPdf), carries its own policy, which is kept: where an
 * answer's own policy is exactly {@see self::FILE_POLICY}, which loads nothing and sandboxes the file, it
 * stands, and every other answer is given the page policy, whatever it carried.
 * A page's address is sent as the referrer only to the frontend itself, and the address of a link's
 * landing, whose query carries the link's secret once, is sent to nobody ({@see SecretFields::inAddress()}).
 * Every answer to a secure request tells the browser to reach the frontend over HTTPS alone for a year,
 * as the server's sign-in pages do, since passwords are typed here (SEC-18); on the connector's listener
 * a request the front states came over HTTPS is secure (App\Http\Middleware\SecureOnConnector), and a
 * plain one, which a browser would not heed it on, is not told.
 */
final readonly class ContentSecurityHeaders
{
    /** The header. */
    public const string HEADER = 'Content-Security-Policy';

    /** The policy. */
    public const string POLICY = "default-src 'self'; img-src 'self' data: blob:; media-src 'self' blob:; script-src 'self'; style-src 'self'; "
        ."connect-src 'self'; font-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    /** The policy of a file that loads nothing and runs nothing, which an answer may carry and keeps. */
    public const string FILE_POLICY = "default-src 'none'; sandbox";

    /** The header that keeps a browser on HTTPS, and its value: a year. */
    public const string TRANSPORT_HEADER = 'Strict-Transport-Security';

    /** How long a browser keeps to HTTPS for the frontend, as the header says it. */
    public const string TRANSPORT_POLICY = 'max-age=31536000';

    /**
     * Set the policy on the answer.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($response->headers->get(self::HEADER) !== self::FILE_POLICY) {
            $response->headers->set(self::HEADER, ApiDocumentationPage::for($request) ?? ChallengePages::policyFor($request, CheckoutPageHosts::for($request)));
        }
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        if ($request->isSecure()) {
            $response->headers->set(self::TRANSPORT_HEADER, self::TRANSPORT_POLICY);
        }
        $response->headers->set('Referrer-Policy', SecretFields::inAddress($request) ? 'no-referrer' : 'same-origin');

        return $response;
    }
}
