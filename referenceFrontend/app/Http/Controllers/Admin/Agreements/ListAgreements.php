<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Agreements;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/agreements`: the Agreements page (docs/design.md AGR-1, AGR-3): a page of the API's list,
 * each agreement with the version people sign now, how long a signature counts and whether it holds
 * memberships, and a link to that version's text. Add agreement, Change and Publish a new version are
 * drawn where the person may manage agreements. A version just published whose change of expiry was
 * refused is said in one sentence ({@see PublishAgreementVersion::NOT_CHANGED}).
 */
final readonly class ListAgreements
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  AdminFeedback  $feedback  The sentence a publish kept for the list.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
        private AdminFeedback $feedback,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $cursor = FormInput::query($request, 'cursor');
        $agreements = $this->api->listAgreements($cursor);
        if ($agreements instanceof Refusal) {
            return $this->pages->refusedPage($agreements, 'listAgreements', 'Agreements');
        }

        return new Response($this->views->make('admin.agreements.index', [
            'agreements' => $agreements,
            'cursor' => $cursor,
            'mayManage' => $this->access->holds(PermissionKey::MembersAgreementManage),
            'notChanged' => $this->feedback->kept(PublishAgreementVersion::NOT_CHANGED)['sentence'] ?? null,
        ])->render());
    }
}
