<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Lists;

use App\ApiClient\ApiClient;
use App\ApiClient\CreateSavedViewRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\ListDeclaration;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/listViews`: saves a list's filters and order as a new view of its report (docs/design.md
 * ADM-1, REP-3), by `createSavedView`, with its name, whether it is shared, the list's filters as the
 * report's parameters and its order, read from the list's address by its reader, and the form's
 * idempotency key, so a second press saves no second view. The browser goes back to the list at the same
 * address with the new view's id in place of any open view's, so the Views button names the new view and
 * Save view then saves into it. A refusal, a name taken among them, is kept on the form.
 */
final readonly class SaveListView
{
    /** The form's name on its page. */
    public const string FORM = 'saveListView';

    /** The form's field of whether the view is shared. */
    public const string SHARED = 'shared';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ListViewForms  $forms  The list the view is saved of.
     * @param  OrganizationTime  $time  The organization's time zone, which a day of the list's filters is in.
     * @param  UrlGenerator  $urls  The form's address.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private ListViewForms $forms,
        private OrganizationTime $time,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form: the name, the tick, the list's address and the idempotency key.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $list = $this->forms->listOf($request);
        if ($list === null) {
            return $this->forms->noList(ShowSaveListView::TITLE);
        }
        $parameters = $list->list->reportParameters($list->query, $this->time->zone());
        $sort = $list->query->get(ListDeclaration::SORT);
        $made = $this->api->createSavedView(new CreateSavedViewRequest(
            (string) $list->list->report,
            FormInput::text($request, 'name'),
            shared: FormInput::ticked($request, self::SHARED),
            sort: $sort ?? Omitted::Field,
            parameters: $parameters === [] ? Omitted::Field : $parameters,
        ), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createSavedView', self::FORM, $this->urls->route('admin.listViews.create', [ListAddress::FIELD => $list->address]));
        }

        return $this->outcome->done($request, $this->forms->backWith($list, $made->id), 'The view was saved.');
    }
}
