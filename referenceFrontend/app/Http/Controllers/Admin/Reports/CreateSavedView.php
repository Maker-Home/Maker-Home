<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiClient;
use App\ApiClient\CreateSavedViewRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/reports/{reportKey}/savedViews`: saves a view of a report (docs/design.md ADM-1, REP-3), by
 * `createSavedView`, with its name, its group and its parameters, and the form's idempotency key, so a
 * second press saves no second view. The browser goes to the report opened with the view, or, for a view
 * saved from an admin list ({@see ListViews::LIST}), to the list opened with it.
 */
final readonly class CreateSavedView
{
    /** The form's name on its page. */
    public const string FORM = 'savedView';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form.
     * @param  string  $reportKey  The report's key, from the path.
     */
    public function __invoke(Request $request, string $reportKey): RedirectResponse
    {
        $choices = ReportChoices::ofViewForm($request);
        $list = ListViews::listOf($request);
        $parameters = $choices->given();
        $made = $this->api->createSavedView(new CreateSavedViewRequest(
            $reportKey,
            FormInput::text($request, 'name'),
            groupBy: $choices->groupBy === '' ? Omitted::Field : $choices->groupBy,
            parameters: $parameters === [] ? Omitted::Field : $parameters,
        ), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createSavedView', self::FORM, $this->urls->route('admin.reports.views.create', ['reportKey' => $reportKey, ...$choices->query(), ...($list === null ? [] : [ListViews::LIST => $list])]));
        }

        $opened = $list === null ? $this->urls->route('admin.reports.view', ['reportKey' => $reportKey, 'savedViewId' => $made->id]) : ListViews::opening($list, $made->id);

        return $this->outcome->done($request, $opened, 'The view was saved.');
    }
}
