<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /.well-known/security.txt`: the frontend's own security contact (docs/design.md SEC-31, RFC
 * 9116), so a person who finds a problem with the security of the site they are on finds where to report
 * it at the address the standard names. The contact is the organization's `securityContact` as
 * readOrganization gives it, already in the form a Contact line takes (`mailto:` and an address, or an
 * https address).
 *
 * The file is made from the answer each time it is asked for, so it says `Expires` a fixed time ahead of
 * the moment it is read, and a visitor's copy may be kept for an hour. While no contact is set the
 * address is not found, since a file with no contact is not one the standard allows; while the API does
 * not answer, or answers what cannot be read, it is unavailable for now and kept by nobody.
 */
final readonly class ShowSecurityContact
{
    /** Where the file is served. */
    public const string ADDRESS = '/.well-known/security.txt';

    /** The type the file is served as. */
    public const string CONTENT_TYPE = 'text/plain; charset=UTF-8';

    /** How a visitor's copy may be kept: an hour, by anyone. */
    public const string CACHE_CONTROL = 'max-age=3600, public';

    /** How far ahead of the moment it is read the file says it expires, in days: well inside the year the standard allows. */
    private const int EXPIRES_AFTER_DAYS = 30;

    /**
     * @param  ApiClient  $api  The organization's contact.
     * @param  ClockInterface  $clock  The time.
     */
    public function __construct(
        private ApiClient $api,
        private ClockInterface $clock,
    ) {}

    /**
     * The file, not found while no contact is set, or unavailable while the API cannot say.
     */
    public function __invoke(): Response
    {
        try {
            $organization = $this->api->readOrganization();
        } catch (UnexpectedAnswer) {
            $organization = null;
        }
        if ($organization === null || $organization instanceof Refusal) {
            return new Response("The security contact cannot be read now. Try again later.\n", 503, ['Content-Type' => self::CONTENT_TYPE, 'Retry-After' => '60', 'Cache-Control' => 'no-store']);
        }
        $contact = $organization->securityContact;
        if ($contact === null || $contact === '' || preg_match('/\s/', $contact) === 1) {
            return new Response("No security contact is published.\n", 404, ['Content-Type' => self::CONTENT_TYPE]);
        }
        $expires = CarbonImmutable::instance($this->clock->now())->utc()->addDays(self::EXPIRES_AFTER_DAYS)->startOfSecond();

        return new Response("Contact: {$contact}\nExpires: {$expires->format('Y-m-d\TH:i:s\Z')}\n", 200, [
            'Content-Type' => self::CONTENT_TYPE,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => self::CACHE_CONTROL,
        ]);
    }
}
