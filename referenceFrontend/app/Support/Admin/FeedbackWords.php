<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\FeedbackCaptureSurface;
use App\ApiClient\FeedbackErrorType;
use App\ApiClient\FeedbackStatus;
use App\ApiClient\FeedbackType;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;

/**
 * A feedback report in the words its pages show (docs/design.md ADM-19): its type, its status with the kit's
 * colour for it, an error's type, what a screenshot or a recording shows, a size, and whether an address the
 * report gives is a link. Every text of a report was written by the page that sent it, so a page draws each as
 * text, and an address is a link only where it is one of this frontend's own pages, by its path alone: never
 * the address the report gives, which could act as the admin who opens it, and never another site. A value a
 * newer server sends that this frontend's client does not know reads as its own words ({@see Words}).
 */
final class FeedbackWords
{
    /** The names of the admin's pages, the first of the two areas whose pages a report's address may link to. */
    private const string ADMIN_PAGES = 'admin.';

    /** The names of the portal's pages, the second. */
    private const string PORTAL_PAGES = 'portal.';

    /** How long a message is shown in a row of the list, in characters. */
    public const int EXCERPT = 120;

    /**
     * A report's type.
     *
     * @param  FeedbackType|string  $type  The type.
     */
    public static function type(FeedbackType|string $type): string
    {
        return match ($type) {
            FeedbackType::Bug => 'Bug',
            FeedbackType::Feature => 'Feature request',
            FeedbackType::Message => 'Message',
            default => Words::of($type),
        };
    }

    /**
     * A report's status.
     *
     * @param  FeedbackStatus|string  $status  The status.
     */
    public static function status(FeedbackStatus|string $status): string
    {
        return match ($status) {
            FeedbackStatus::New => 'New',
            FeedbackStatus::Done => 'Done',
            FeedbackStatus::Declined => 'Declined',
            default => Words::of($status),
        };
    }

    /**
     * The kit's colour for a status's badge: blue while new, green once done, grey once declined.
     *
     * @param  FeedbackStatus|string  $status  The status.
     * @return string The badge's class.
     */
    public static function statusBadge(FeedbackStatus|string $status): string
    {
        return match ($status) {
            FeedbackStatus::New => 'badge bg-blue-lt',
            FeedbackStatus::Done => 'badge bg-success-lt',
            default => 'badge bg-secondary-lt',
        };
    }

    /**
     * An error's type.
     *
     * @param  FeedbackErrorType|string  $type  The type.
     */
    public static function errorType(FeedbackErrorType|string $type): string
    {
        return match ($type) {
            FeedbackErrorType::Exception => 'Error',
            FeedbackErrorType::Rejection => 'Unhandled rejection',
            FeedbackErrorType::Resource => 'Failed to load',
            FeedbackErrorType::ConsoleError => 'Console error',
            FeedbackErrorType::ConsoleWarning => 'Console warning',
            FeedbackErrorType::Other => 'Other',
            default => Words::of($type),
        };
    }

    /**
     * What a screenshot or a recording shows, as the browser told the page; null where it did not.
     *
     * @param  FeedbackCaptureSurface|string|null  $surface  What it shows.
     */
    public static function surface(FeedbackCaptureSurface|string|null $surface): ?string
    {
        return match ($surface) {
            null => null,
            FeedbackCaptureSurface::Browser => 'This tab',
            FeedbackCaptureSurface::Window => 'A window, which may show more than the page',
            FeedbackCaptureSurface::Monitor => 'A whole screen, which may show more than the page',
            default => Words::of($surface),
        };
    }

    /**
     * A message cut to the length a row shows.
     *
     * @param  string  $message  The message.
     */
    public static function excerpt(string $message): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $message));

        return mb_strlen($line) > self::EXCERPT ? mb_substr($line, 0, self::EXCERPT - 1).'…' : $line;
    }

    /**
     * A size in bytes, in the unit that reads best.
     *
     * @param  int  $bytes  The size.
     */
    public static function bytes(int $bytes): string
    {
        return match (true) {
            $bytes >= 1_048_576 => number_format($bytes / 1_048_576, 1).' MB',
            $bytes >= 1024 => number_format($bytes / 1024).' KB',
            default => $bytes.' bytes',
        };
    }

    /**
     * The path of a page of this frontend that an address the report gives names, to be a link; null where the
     * address is not one: another scheme or site, or a path that is no page of the admin's area or the portal,
     * whose pages show and never act when opened.
     *
     * @param  string  $address  The address, as the report gives it.
     * @param  Request  $request  The request drawing the page, whose host is the frontend's own.
     * @param  Router  $router  The frontend's routes.
     */
    public static function ownPage(string $address, Request $request, Router $router): ?string
    {
        $parts = parse_url($address);
        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || strtolower($parts['host'] ?? '') !== strtolower($request->getHost())
            || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $path = $parts['path'] ?? '/';
        if (! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }
        try {
            $route = $router->getRoutes()->match(Request::create($path, 'GET'));
        } catch (\Throwable) {
            return null;
        }
        $name = (string) $route->getName();
        if (! str_starts_with($name, self::ADMIN_PAGES) && ! str_starts_with($name, self::PORTAL_PAGES)) {
            return null;
        }
        $query = $parts['query'] ?? null;

        return $path.($query === null || $query === '' ? '' : '?'.$query);
    }
}
