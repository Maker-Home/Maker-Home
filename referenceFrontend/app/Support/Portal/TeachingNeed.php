<?php

declare(strict_types=1);

namespace App\Support\Portal;

/**
 * One row of "Classes that need a teacher" on the page of classes (docs/design.md EVT-18, POR-12): a course
 * the person is an instructor of that needs a teacher, with how many people want it, or a coming class of
 * one with no instructor, with when and where. The row offers either Offer to teach, a link to its form,
 * or, where the person's offer for it is open, the mark "You offered" and Withdraw, which sends back the
 * offer's id and version tag (App\Support\Admin\RecordTags).
 */
final readonly class TeachingNeed
{
    /**
     * @param  string  $title  The course's name, or the class's title.
     * @param  bool  $requested  Whether it is a course that people want, marked "Requested"; false for a class, marked "Scheduled".
     * @param  string  $line  "3 people want it" for a course; when and where for a class.
     * @param  ?string  $offer  The address of the form Offer to teach; null where the person's offer is open.
     * @param  ?string  $withdraw  The address that withdraws the person's open offer; null where none is open.
     * @param  string  $offerId  The open offer's id; empty where none is open.
     * @param  string  $etag  The open offer's version tag, as the list read it; empty where none is open.
     */
    public function __construct(
        public string $title,
        public bool $requested,
        public string $line,
        public ?string $offer,
        public ?string $withdraw,
        public string $offerId = '',
        public string $etag = '',
    ) {}
}
