<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Feedback;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\FeedbackReportList;
use App\ApiClient\FeedbackStatus;
use App\ApiClient\FeedbackType;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Support\Admin\FeedbackWords;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * The list of feedback reports as it declares itself (docs/design.md ADM-1, ADM-19, listFeedbackReports,
 * readFeedbackReportNeighbors): the type, the status, the page a report was sent from and its sender, each
 * shown from the start, and the built-in view New, which the menu opens it on. It has no search, no orders
 * and no report, since the operation takes none of them. It asks the API for a page of the list with the
 * query as the list's reader kept it, and a report's page opened from it steps through it, its neighbors
 * read under the same filters.
 */
final readonly class FeedbackList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.feedback.list';

    /** The operation that answers the list. */
    public const string OPERATION = 'listFeedbackReports';

    /** The address's field of the type. */
    public const string TYPE = 'type';

    /** The address's field of the status. */
    public const string STATUS = 'status';

    /** The address's field of the page. */
    public const string PAGE = 'page';

    /** The address's field of the sender. */
    public const string SENDER = 'senderId';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a report's neighbors.
     * @param  UrlGenerator  $urls  The list's address.
     */
    public function __construct(private ApiClient $api, private ApiPool $pool, private UrlGenerator $urls) {}

    /**
     * The address of the list's view New, where the menu's way in leads.
     */
    public function newAddress(): string
    {
        return $this->urls->route(self::ROUTE, self::newQuery());
    }

    /**
     * The list's declaration, which AdminFeedbackServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $types = [];
        foreach (FeedbackType::cases() as $type) {
            $types[$type->value] = FeedbackWords::type($type);
        }
        $statuses = [];
        foreach (FeedbackStatus::cases() as $status) {
            $statuses[$status->value] = FeedbackWords::status($status);
        }

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::choice(self::TYPE, 'Type', $types)->shownFromStart(),
                ListFilter::choice(self::STATUS, 'Status', $statuses)->shownFromStart(),
                ListFilter::text(self::PAGE, 'Page')->shownFromStart(),
                ListFilter::person(self::SENDER, 'Sender')->shownFromStart(),
            ],
            views: [self::newView()],
            neighbors: self::class,
        );
    }

    /**
     * The built-in view New: the reports no admin has closed yet.
     */
    public static function newView(): BuiltInView
    {
        return new BuiltInView('New', [self::STATUS => FeedbackStatus::New->value]);
    }

    /**
     * The query of the view New, its key included, which the menu's way in carries.
     *
     * @return array<string, string>
     */
    public static function newQuery(): array
    {
        $new = self::newView();

        return [...$new->query, ListDeclaration::VIEW => $new->key()];
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): FeedbackReportList|Refusal
    {
        $type = $query->get(self::TYPE);
        $status = $query->get(self::STATUS);

        return $this->api->listFeedbackReports(
            type: $type === null ? null : FeedbackType::tryFrom($type),
            status: $status === null ? null : FeedbackStatus::tryFrom($status),
            page: $query->get(self::PAGE),
            senderId: $query->get(self::SENDER),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        );
    }

    /**
     * Ask for a report's neighbors in the list, under the same filters.
     *
     * @param  string  $recordId  The report's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        $type = $query->get(self::TYPE);
        $status = $query->get(self::STATUS);

        return $this->pool->readFeedbackReportNeighbors(
            $recordId,
            type: $type === null ? null : FeedbackType::tryFrom($type),
            status: $status === null ? null : FeedbackStatus::tryFrom($status),
            page: $query->get(self::PAGE),
            senderId: $query->get(self::SENDER),
        );
    }
}
