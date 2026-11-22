<?php

declare(strict_types=1);

namespace App\Services\Announcements;

use App\ApiClient\Announcement;
use App\ApiClient\AnnouncementStatus;
use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\OrganizationTime;
use App\Support\Portal\VersionBody;
use Psr\Log\LoggerInterface;

/**
 * The announcements a home's card shows (docs/design.md MSG-12): the {@see self::SHOWN} newest current ones
 * the caller is given, the newest start first, read in one call, `listAnnouncements` with the status current. The
 * server alone decides which the caller is given: a visitor's call carries no token and is given those
 * shown on the website, and a person signed in is given every current one. Each is its title, the day it
 * starts in the organization's time, and its body read with its marks ({@see VersionBody}), so the
 * card draws it as a document's text is drawn and nothing in it runs or loads from elsewhere. Where the
 * list cannot be read the card is not drawn, and the reason is logged.
 */
final readonly class HomeAnnouncements
{
    /** How many a home shows. */
    public const int SHOWN = 3;

    /** How the day is said: "Friday, December 18". */
    private const string DAY = 'l, F j';

    /**
     * @param  ApiClient  $api  The API, with the caller's token where there is one.
     * @param  OrganizationTime  $time  The organization's time zone, in which the day is said.
     * @param  LoggerInterface  $log  Where a list that could not be read is told.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private LoggerInterface $log,
    ) {}

    /**
     * The announcements to show, the newest start first; none where there is none or they could not be read.
     *
     * @return list<array{title: string, day: string, text: VersionBody}>
     */
    public function shown(): array
    {
        try {
            $listed = $this->api->listAnnouncements(AnnouncementStatus::Current, null, self::SHOWN);
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The announcements could not be read', ['reason' => $failure->getMessage()]);

            return [];
        }
        if ($listed instanceof Refusal) {
            $this->log->warning('The announcements could not be read', ['code' => $listed->error->code]);

            return [];
        }
        $zone = $this->time->zone();

        return array_map(static fn (Announcement $announcement): array => [
            'title' => $announcement->title,
            'day' => $announcement->startsAt->setTimezone($zone)->format(self::DAY),
            'text' => VersionBody::of($announcement->body, null),
        ], array_slice($listed->items, 0, self::SHOWN));
    }
}
