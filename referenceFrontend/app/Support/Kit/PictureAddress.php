<?php

declare(strict_types=1);

namespace App\Support\Kit;

use App\ApiClient\ApiClient;
use App\ApiClient\FileAnswer;
use App\ApiClient\Refusal;
use App\Http\Controllers\Photos\ShowPhoto;
use App\Http\Controllers\Pictures\ShowPublicPicture;

/**
 * A picture the API gives as the URL of its read (docs/design.md MEM-13, EVT-1, SVC-1, `photoUrl` and
 * `picture`), as a page draws it. A page drawn for a signed-in person draws it at the frontend's one address
 * for pictures ({@see ShowPhoto}), which passes the read on with the caller's own credentials. A visitor's
 * page and the Open Graph tags draw an event's, a course's or an item's picture at the API's own path under
 * the frontend's address ({@see ShowPublicPicture}), which reads it as nobody (SEC-62). The page never builds
 * a picture's address from an id: it takes the path and the version of the URL the API gave, and only the
 * paths of the API's picture reads are taken, so the frontend passes on nothing else.
 */
final class PictureAddress
{
    /** The query that tells one picture from another, as the API gives it. */
    public const string VERSION = 'v';

    /**
     * The pattern of the paths of an event's, a course's and an item's picture, and of an approved picture of a
     * review of a course's classes, which the public address serves.
     */
    public const string PUBLIC_PATTERN = '((events|courses|items)/[A-Za-z0-9]{22,64}/pictures/[A-Za-z0-9]{22,64}|courses/[A-Za-z0-9]{22,64}/classReviewPictures/[A-Za-z0-9]{22,64})';

    /** The route's pattern for the path it takes: one of the API's picture reads under `/api/v1/`, ids of letters and digits. */
    public const string PATTERN = '(people/[A-Za-z0-9]{22,64}/photo|events/[A-Za-z0-9]{22,64}/instructors/[A-Za-z0-9]{22,64}/photo|eventRegistrations/[A-Za-z0-9]{22,64}/photo|presencePhotos/[A-Za-z0-9]{22,64}|classReviewPictures/[A-Za-z0-9]{22,64}|reimbursementRequests/[A-Za-z0-9]{22,64}/receipts/[A-Za-z0-9]{22,64}|'.self::PUBLIC_PATTERN.')';

    /** Where the frontend's address for pictures begins (routes/web/photos.php). */
    public const string PREFIX = '/photos/';

    /** Where the API's paths begin. */
    private const string API = '/api/v1/';

    /**
     * The address a page draws a picture from, or null where there is none or the URL is not one of the
     * API's picture reads. The URL is the API's, or the frontend's own public address of a picture, which
     * the server hands a listing (EVT-38).
     *
     * @param  ?string  $url  The URL the API gave; null for none.
     * @param  bool  $public  Whether the page is a visitor's or the Open Graph tags, which take the public address
     *                        of an event's, a course's or an item's picture and no other; false for a page drawn
     *                        for a signed-in person.
     */
    public static function of(?string $url, bool $public = false): ?string
    {
        if ($url === null) {
            return null;
        }
        $path = parse_url($url, PHP_URL_PATH);
        if (! is_string($path)) {
            return null;
        }
        $path = str_starts_with($path, self::API) ? substr($path, strlen(self::API)) : ltrim($path, '/');
        if ($public) {
            return preg_match('#\A'.self::PUBLIC_PATTERN.'\z#', $path) === 1 ? '/'.$path : null;
        }
        if (preg_match('#\A'.self::PATTERN.'\z#', $path) !== 1) {
            return null;
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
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
            count($parts) === 5 && $parts[0] === 'events' && $parts[2] === 'instructors' => $api->readEventInstructorPhoto($parts[1], $parts[3]),
            count($parts) === 3 && $parts[0] === 'eventRegistrations' => $api->readEventRegistrationPhoto($parts[1]),
            count($parts) === 2 && $parts[0] === 'presencePhotos' => $api->readPresencePhoto($parts[1]),
            count($parts) === 4 && $parts[0] === 'events' && $parts[2] === 'pictures' => $api->readEventPicture($parts[1], $parts[3]),
            count($parts) === 4 && $parts[0] === 'courses' && $parts[2] === 'pictures' => $api->readCoursePicture($parts[1], $parts[3]),
            count($parts) === 4 && $parts[0] === 'items' && $parts[2] === 'pictures' => $api->readItemPicture($parts[1], $parts[3]),
            count($parts) === 4 && $parts[0] === 'reimbursementRequests' && $parts[2] === 'receipts' => $api->readReimbursementReceipt($parts[1], $parts[3]),
            count($parts) === 4 && $parts[0] === 'courses' && $parts[2] === 'classReviewPictures' => $api->readCourseClassReviewPicture($parts[1], $parts[3]),
            count($parts) === 2 && $parts[0] === 'classReviewPictures' => $api->readClassReviewPicture($parts[1]),
            default => null,
        };
    }
}
