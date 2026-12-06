<?php

declare(strict_types=1);

namespace App\Support\Kit;

use App\ApiClient\ApiClient;
use App\ApiClient\FileAnswer;
use App\ApiClient\Refusal;
use App\Http\Controllers\Photos\ShowPhoto;

/**
 * A picture the API gives as the address of its read (docs/design.md MEM-13, `photoUrl`), as a page draws it:
 * at the frontend's one address for pictures ({@see ShowPhoto}), which passes the read on with the
 * caller's own credentials. The page never builds a picture's address from an id: it takes the path and the
 * version of the address the API gave, and only the paths of the API's picture reads are taken, so the
 * frontend passes on nothing else.
 */
final class PhotoAddress
{
    /** The query that tells one picture from another, as the API gives it. */
    public const string VERSION = 'v';

    /** The route's pattern for the path it takes: one of the API's picture reads under `/api/v1/`, ids of letters and digits. */
    public const string PATTERN = '(people/[A-Za-z0-9]{22,64}/photo|events/[A-Za-z0-9]{22,64}/instructors/[A-Za-z0-9]{22,64}/photo|eventRegistrations/[A-Za-z0-9]{22,64}/photo|presencePhotos/[A-Za-z0-9]{22,64})';

    /** Where the frontend's address for pictures begins (routes/web/photos.php). */
    public const string PREFIX = '/photos/';

    /** Where the API's paths begin. */
    private const string API = '/api/v1/';

    /**
     * The address a page draws a picture from, or null where there is none or the address is not one of the
     * API's picture reads.
     *
     * @param  ?string  $photoUrl  The address the API gave; null for none.
     */
    public static function of(?string $photoUrl): ?string
    {
        if ($photoUrl === null) {
            return null;
        }
        $path = parse_url($photoUrl, PHP_URL_PATH);
        if (! is_string($path) || ! str_starts_with($path, self::API)) {
            return null;
        }
        $path = substr($path, strlen(self::API));
        if (preg_match('#\A'.self::PATTERN.'\z#', $path) !== 1) {
            return null;
        }
        parse_str((string) parse_url($photoUrl, PHP_URL_QUERY), $query);
        $version = $query[self::VERSION] ?? null;

        return self::PREFIX.$path.(is_string($version) && preg_match('/\A[A-Za-z0-9]{1,64}\z/', $version) === 1 ? '?'.self::VERSION.'='.$version : '');
    }

    /**
     * The picture at a path the route took, read with the caller's own credentials by the operation its shape
     * names; null for a path that is no picture read.
     *
     * @param  ApiClient  $api  The API, as the caller.
     * @param  string  $path  The path under `/api/v1/`.
     */
    public static function read(ApiClient $api, string $path): FileAnswer|Refusal|null
    {
        $parts = explode('/', $path);

        return match (true) {
            preg_match('#\A'.self::PATTERN.'\z#', $path) !== 1 => null,
            count($parts) === 3 && $parts[0] === 'people' && $parts[2] === 'photo' => $api->readPersonPhoto($parts[1]),
            count($parts) === 5 && $parts[0] === 'events' => $api->readEventInstructorPhoto($parts[1], $parts[3]),
            count($parts) === 3 && $parts[0] === 'eventRegistrations' => $api->readEventRegistrationPhoto($parts[1]),
            count($parts) === 2 && $parts[0] === 'presencePhotos' => $api->readPresencePhoto($parts[1]),
            default => null,
        };
    }
}
