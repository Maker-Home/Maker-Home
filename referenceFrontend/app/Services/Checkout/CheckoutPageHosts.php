<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\ApiClient\CheckoutsHosts;
use App\Contracts\RandomSource;
use App\Http\Middleware\ContentSecurityHeaders;
use Illuminate\Http\Request;

/**
 * The content security policy of a checkout page (docs/design.md SEC-18, SEC-19, PAY-2, decision 58 of the
 * phase 2 plan): the strict policy every page carries, with the outside hosts the checkout's payment
 * plugin names added, each under the directive it is for: scripts, frames, connections, images, styles and
 * fonts. The checkout page names the hosts on its own request ({@see allow()}), and the one middleware that
 * writes the policy ({@see ContentSecurityHeaders}) asks for it here, for a page under `/checkout` alone:
 * every other page keeps the strict policy whatever its request carries. A host comes as the server gives
 * it, a host's name in lower case such as `js.example.com`, with a wildcard only as its first label and
 * only before two labels or more, and is allowed over HTTPS alone, written `https://js.example.com`: so
 * nothing a plugin names can open the policy wider than that host, or the hosts under one domain, over
 * HTTPS. Anything else, such as an address with a scheme or a path, is left out.
 *
 * Where the checkout's presentation names the attribute its company's script reads a nonce from, the page
 * makes a nonce for its one answer ({@see makeNonce()}) and keeps it here ({@see allowNonce()}), and the
 * policy names it in `script-src` and `style-src`, so the elements that script writes into the page run.
 * The nonce is never logged. A page that keeps none has its policy exactly as before, and the policy never
 * allows inline script or style by any other means.
 */
final class CheckoutPageHosts
{
    /** The request attribute a checkout page's hosts are kept under for the one answer. */
    public const string ATTRIBUTE = 'mh.checkoutHosts';

    /** The request attribute a checkout page's nonce is kept under for the one answer. */
    public const string NONCE = 'mh.checkoutNonce';

    /** How many random bytes a nonce is made of: 128 bits. */
    public const int NONCE_BYTES = 16;

    /** What a nonce looks like: random bytes in base 64, as a policy's nonce source takes it. */
    private const string NONCE_PATTERN = '/^[A-Za-z0-9+\/]{22,}={0,2}\z/';

    /** What the name of the attribute a script reads the nonce from must be: `data-` and then lower-case letters, digits and hyphens. */
    private const string NONCE_ATTRIBUTE = '/^data-[a-z0-9][a-z0-9-]*\z/';

    /** The most characters that name has. */
    private const int NONCE_ATTRIBUTE_MAX_LENGTH = 64;

    /** The paths whose answers may carry a checkout's hosts. */
    public const string PATHS = 'checkout/*';

    /** The directives a plugin's hosts are added to, by the name the API gives each list. */
    private const array DIRECTIVES = [
        'script' => 'script-src',
        'frame' => 'frame-src',
        'connect' => 'connect-src',
        'image' => 'img-src',
        'style' => 'style-src',
        'font' => 'font-src',
    ];

    /**
     * What a host must be to be allowed, as the server's checkout hosts hold one: labels of letters,
     * digits and hyphens joined by dots, the last beginning with a letter, and a wildcard only as the
     * first label and only before at least two labels more, so it never covers a whole top-level domain.
     */
    private const string HOST = '/^(?:\*\.(?=[a-z0-9-]+\.[a-z0-9]))?(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/';

    /** The longest host name. */
    private const int HOST_MAX_LENGTH = 253;

    /**
     * Let the answer to this request allow the hosts given, in addition to any named already.
     *
     * @param  Request  $request  The checkout page's request.
     * @param  CheckoutsHosts  ...$hosts  The hosts the checkout's presentation and its plugin's script name.
     */
    public static function allow(Request $request, CheckoutsHosts ...$hosts): void
    {
        $allowed = self::allowed($request);
        foreach ($hosts as $given) {
            foreach (array_keys(self::DIRECTIVES) as $list) {
                foreach ($given->{$list} as $host) {
                    $host = strtolower($host);
                    if (strlen($host) <= self::HOST_MAX_LENGTH && preg_match(self::HOST, $host) === 1) {
                        $allowed[$list][] = 'https://'.$host;
                    }
                }
            }
        }
        $request->attributes->set(self::ATTRIBUTE, $allowed);
    }

    /**
     * The name of the attribute a script reads the nonce from, as the checkout's presentation gives it,
     * where it is one the page may write: `data-` and then lower-case letters, digits and hyphens, at most
     * 64 characters. Null where none is given or the name is not of that form, and the page then makes no
     * nonce.
     *
     * @param  ?string  $given  The name the presentation gives.
     */
    public static function nonceAttribute(?string $given): ?string
    {
        return $given !== null && strlen($given) <= self::NONCE_ATTRIBUTE_MAX_LENGTH && preg_match(self::NONCE_ATTRIBUTE, $given) === 1 ? $given : null;
    }

    /**
     * A new nonce, for one answer alone: 128 bits from the random source, in base 64.
     *
     * @param  RandomSource  $random  The operating system's random source.
     */
    public static function makeNonce(RandomSource $random): string
    {
        return base64_encode($random->bytes(self::NONCE_BYTES));
    }

    /**
     * Let the answer to this request allow the nonce given in its scripts and its styles. A value that is
     * not of a nonce's form is not kept.
     *
     * @param  Request  $request  The checkout page's request.
     * @param  string  $nonce  The nonce made for this answer.
     */
    public static function allowNonce(Request $request, #[\SensitiveParameter] string $nonce): void
    {
        if (preg_match(self::NONCE_PATTERN, $nonce) === 1) {
            $request->attributes->set(self::NONCE, $nonce);
        }
    }

    /**
     * The policy for the answer to a request: the strict one, with the hosts a checkout page allowed and
     * the nonce it made.
     *
     * @param  Request  $request  The request answered.
     */
    public static function for(Request $request): string
    {
        $onCheckout = $request->is(self::PATHS);
        $allowed = $onCheckout ? self::allowed($request) : [];
        $nonce = $onCheckout ? $request->attributes->get(self::NONCE) : null;
        $nonce = is_string($nonce) && preg_match(self::NONCE_PATTERN, $nonce) === 1 ? $nonce : null;
        if ($allowed === [] && $nonce === null) {
            return ContentSecurityHeaders::POLICY;
        }
        $sources = [
            'script-src' => ["'self'"],
            'frame-src' => ["'self'"],
            'connect-src' => ["'self'"],
            'img-src' => ["'self'", 'data:'],
            'style-src' => ["'self'"],
            'font-src' => ["'self'"],
        ];
        foreach ($allowed as $list => $hosts) {
            $sources[self::DIRECTIVES[$list]] = array_values(array_unique([...$sources[self::DIRECTIVES[$list]], ...$hosts]));
        }
        if ($nonce !== null) {
            $sources['script-src'][] = "'nonce-{$nonce}'";
            $sources['style-src'][] = "'nonce-{$nonce}'";
        }
        $policy = "default-src 'self'";
        foreach ($sources as $directive => $directiveSources) {
            $policy .= '; '.$directive.' '.implode(' ', $directiveSources);
        }

        return $policy."; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";
    }

    /**
     * The hosts the request allows so far, by the API's name of each list.
     *
     * @param  Request  $request  The request.
     * @return array<string, list<string>>
     */
    private static function allowed(Request $request): array
    {
        $kept = $request->attributes->get(self::ATTRIBUTE);
        $allowed = [];
        foreach (is_array($kept) ? $kept : [] as $list => $hosts) {
            if (is_string($list) && array_key_exists($list, self::DIRECTIVES) && is_array($hosts)) {
                $allowed[$list] = array_values(array_filter($hosts, is_string(...)));
            }
        }

        return $allowed;
    }
}
