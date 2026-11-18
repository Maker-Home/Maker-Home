<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Pages;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `PATCH /admin/pages/{pageId}`: change a page from its form (docs/design.md CNT-1, CNT-4, changeDocument),
 * which keeps it as its next version, and go back to its page. The page is read first
 * (readManagedDocument), so that only what differs from it is sent, with the version the form was drawn
 * from: a change someone else saved meanwhile is refused in the API's words, and nothing is overwritten.
 * Where nothing differs, nothing is sent. Sent with Preview, nothing is changed: the form is drawn again
 * with what was typed and the text shown as members will see it, the page's files among it. A refusal
 * goes back to the form in the API's words, with what was typed put back.
 */
final readonly class ChangePage
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PageForm  $form  The form, drawn again for Preview.
     * @param  UrlGenerator  $urls  The page and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  A fault of the form found here.
     */
    public function __construct(
        private ApiClient $api,
        private PageForm $form,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
    ) {}

    /**
     * Send it, or preview it.
     *
     * @param  Request  $request  The form, with the fields of {@see PageInput}.
     * @param  string  $pageId  The page's id, from the path.
     */
    public function __invoke(Request $request, string $pageId): Response|RedirectResponse
    {
        $backTo = $this->urls->route('admin.pages.edit', ['pageId' => $pageId]);
        $page = $this->api->readManagedDocument($pageId);
        if ($page instanceof Refusal) {
            return $this->outcome->refused($request, $page, 'readManagedDocument', PageForm::FORM, $backTo);
        }
        $input = PageInput::fromRequest($request);
        $fromVersion = FormInput::wholeNumberOf(FormInput::text($request, PageInput::FROM_VERSION)) ?? $page->version;
        if (PageInput::previewing($request)) {
            return $this->form->draw($page, $input, true, null, $fromVersion);
        }
        $shown = $this->urls->route('admin.pages.show', ['pageId' => $pageId]);
        $change = $input->toChange($page, $fromVersion);
        if ($change === null) {
            return $this->outcome->done($request, $shown, 'Nothing was changed.');
        }
        if ($change instanceof ShownRefusal) {
            $this->feedback->refused($change, PageForm::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $changed = $this->api->changeDocument($pageId, $change);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeDocument', PageForm::FORM, $backTo);
        }

        return $this->outcome->done($request, $shown, 'The page was saved as version '.$changed->version.'.');
    }
}
