<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassReviews;

use App\ApiClient\ApiPool;
use App\ApiClient\ClassReviewList as Reviews;
use App\ApiClient\ClassReviewPictureStanding;
use App\ApiClient\ClassReviewState;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Events\CourseChoices;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\ClassReviewWords;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The list of class reviews as it declares itself (docs/design.md ADM-1, EVT-47, listClassReviews): the
 * filters Course, Status, May be quoted and Answered, each shown from the start, and the built-in views
 * Answered and May be quoted. It has no search, no orders and no stepping, since the API has none of them
 * for reviews: a row opens its review in the modal. It asks the API for a page of the list with the query
 * as the list's reader kept it.
 */
final readonly class ClassReviewList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.classReviews.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listClassReviews';

    /** The address's field of the course. */
    public const string COURSE = 'courseId';

    /** The address's field of the state. */
    public const string STATE = 'state';

    /** The address's field of whether the words may be quoted. */
    public const string QUOTABLE = 'quotable';

    /** The address's field of the reviews' pictures, waiting or approved. */
    public const string PICTURES = 'pictures';

    /** The address's field of the first day of Answered. */
    public const string FROM = 'answeredFrom';

    /** The address's field of the day Answered ends before. */
    public const string BEFORE = 'answeredBefore';

    /** The address's field of Answered's preset. */
    public const string PRESET = 'answeredPreset';

    /** How many reviews a page of the list shows. */
    private const int PAGE_SIZE = 50;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $time  The organization's time zone, in which a day of Answered begins.
     */
    public function __construct(
        private ApiPool $pool,
        private OrganizationTime $time,
    ) {}

    /**
     * The list's declaration, which ClassReviewsAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::record(self::COURSE, 'Course', CourseChoices::class)->shownFromStart(),
                ListFilter::choice(self::STATE, 'Status', ClassReviewWords::states())->shownFromStart(),
                ListFilter::yesOrNo(self::QUOTABLE, 'May be quoted')->shownFromStart(),
                ListFilter::choice(self::PICTURES, 'Pictures', ClassReviewWords::pictureStandings())->shownFromStart(),
                ListFilter::days(self::FROM, self::BEFORE, 'Answered')->asMoments()->withPreset(self::PRESET)->shownFromStart(),
            ],
            views: [
                new BuiltInView('Answered', [self::STATE => ClassReviewState::Answered->value]),
                new BuiltInView('May be quoted', [self::QUOTABLE => 'yes']),
                new BuiltInView('Pictures to approve', [self::PICTURES => ClassReviewPictureStanding::Waiting->value]),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): Reviews|Refusal
    {
        $zone = $this->time->zone();

        return $this->pool->listClassReviews(
            courseId: $query->get(self::COURSE),
            state: ClassReviewState::tryFrom($query->get(self::STATE) ?? ''),
            quotable: $query->bool(self::QUOTABLE),
            pictures: ClassReviewPictureStanding::tryFrom($query->get(self::PICTURES) ?? ''),
            answeredFrom: $query->moment(self::FROM, $zone),
            answeredBefore: $query->moment(self::BEFORE, $zone),
            answeredPreset: $query->preset(self::PRESET)?->value,
            cursor: $query->get(ListDeclaration::CURSOR),
            limit: self::PAGE_SIZE,
            returnTotalSize: true,
        )->answer();
    }
}
