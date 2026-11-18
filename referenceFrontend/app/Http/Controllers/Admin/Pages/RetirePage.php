<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Pages;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/pages/{pageId}`: delete a page, from the box on its page that asks first
 * (docs/design.md CNT-1, CNT-4, retireDocument). It is shown to nobody from then on and its files are
 * removed; it and every version of it are kept, and the list still shows it, as deleted. A refusal is
 * shown on the page in the API's words.
 */
final readonly class RetirePage
{
    /** The form's name on the page. */
    public const string FORM = 'retire';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list and the page.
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
     * @param  Request  $request  The form's request.
     * @param  string  $pageId  The page's id, from the path.
     */
    public function __invoke(Request $request, string $pageId): RedirectResponse
    {
        $retired = $this->api->retireDocument($pageId);
        if ($retired instanceof Refusal) {
            return $this->outcome->refused($request, $retired, 'retireDocument', self::FORM, $this->urls->route('admin.pages.show', ['pageId' => $pageId]));
        }

        return $this->outcome->done($request, $this->urls->route('admin.pages.index'), $retired->title.' was deleted. Nobody is shown it now, and its versions are kept.');
    }
}
