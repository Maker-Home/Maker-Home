<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\SearchEngines;

use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Response;

/**
 * `GET /robots.txt`: the frontend's robots file (docs/design.md POR-24; docs/codingStandards.md, Pages),
 * drawn here: it allows the public pages, disallows the prefixes of the sign-in, the portal, the admin
 * screens, the hardware's pages, the component pages and every page that acts on a link from a message or
 * holds one person's purchase, with the public pages under one of them allowed, and names the sitemap ({@see ShowSitemap}). It keeps a crawler from those
 * pages; it does not keep a page out of search, which the shell's `noindex` does (section 21). It reads
 * nothing and opens no session, so anyone may keep it for an hour.
 */
final readonly class ShowRobots
{
    /** Where the file is served. */
    public const string URL = '/robots.txt';

    /** The prefixes no crawler is to follow, each a first segment of a path of the frontend. */
    public const array DISALLOWED = [
        '/sign-in',
        '/sign-out',
        '/portal',
        '/admin',
        '/hardware',
        '/components',
        '/development',
        '/checkout',
        '/confirm',
        '/registrations',
        '/lists',
        '/pay',
        '/sign',
        '/waitlist',
        '/no-show-appeals',
        '/session-reviews',
        '/membership-invitation',
        '/option-payment',
        '/walk-in',
    ];

    /** The public pages under a disallowed prefix, which a crawler may follow: the most specific rule wins. */
    public const array ALLOWED = ['/lists/join'];

    /**
     * @param  UrlGenerator  $urls  The sitemap's address.
     */
    public function __construct(private UrlGenerator $urls) {}

    /**
     * The file.
     */
    public function __invoke(): Response
    {
        $lines = ['User-agent: *', 'Allow: /'];
        foreach (self::ALLOWED as $path) {
            $lines[] = 'Allow: '.$path;
        }
        foreach (self::DISALLOWED as $prefix) {
            $lines[] = 'Disallow: '.$prefix;
        }
        $lines[] = '';
        $lines[] = 'Sitemap: '.$this->urls->route('public.sitemap');

        return new Response(implode("\n", $lines)."\n", 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'max-age=3600, public',
        ]);
    }
}
