<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\TeachingOffer;

/**
 * One open offer to teach under its course's row of "Courses you teach" on the page of classes
 * (docs/design.md EVT-18, POR-12): what it offers in one line, "You offered: Laser cutting on Monday,
 * Mon 2 March" for a class or "You offered: Mon 9 March, 6:00 pm; Sat 14 March, 10:00 am" for a course,
 * and Withdraw, which sends back the offer's id and version tag (App\Support\Admin\RecordTags).
 */
final readonly class OpenTeachingOffer
{
    /** What the line starts with. */
    public const string OFFERED = 'You offered: ';

    /**
     * @param  string  $line  What it offers, in one line.
     * @param  string  $withdraw  The address that withdraws it.
     * @param  string  $id  The offer's id.
     * @param  string  $etag  The offer's version tag, as the list read it.
     */
    public function __construct(
        public string $line,
        public string $withdraw,
        public string $id,
        public string $etag,
    ) {}

    /**
     * The row for one open offer.
     *
     * @param  TeachingOffer  $offer  The offer, as the person's list of offers answers it.
     * @param  string  $withdraw  The address that withdraws it.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function of(TeachingOffer $offer, string $withdraw, \DateTimeZone $zone): self
    {
        if ($offer->event !== null) {
            $what = $offer->event->title.($offer->event->startsAt !== null ? ', '.$offer->event->startsAt->setTimezone($zone)->format(CourseCard::DAY) : '');
        } else {
            $what = implode('; ', array_map(static fn (\DateTimeImmutable $start): string => $start->setTimezone($zone)->format('D j F, g:i a'), $offer->starts));
        }

        return new self(self::OFFERED.$what, $withdraw, $offer->id, $offer->etag);
    }
}
