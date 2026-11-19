<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Pages;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `PATCH /admin/pages/{pageId}`: save a page from its form (docs/design.md CNT-1, CNT-4, CNT-7), and go back to
 * its page. The page is read first (readManagedDocument), so that only what differs from it is sent: a new
 * title or text is published as the page's next version (publishDocumentVersion), with the version the form
 * was drawn from and the idempotency key the form carries, so a change someone else saved meanwhile is refused
 * in the API's words and nothing is overwritten; a new audience is set on the page (changeDocument), which
 * writes no version. Where both differ, the narrower audience is in force whenever the new text can be read:
 * an audience that plainly widens the page's ({@see PageInput::widens()}) is set after the text is published,
 * and any other is set first, so that where it is refused nothing is published and the form says the page was
 * not saved. Where nothing differs, nothing is sent. Sent with Preview, nothing is changed: the form is drawn
 * again with what was typed and the text shown as members will see it, the page's files among it. A refusal
 * goes back to the form in the API's words, with what was typed put back; where the version was published and
 * a widening audience then refused, the page says so, with the refusal under it.
 */
final readonly class ChangePage
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PageForm  $form  The form, drawn again for Preview.
     * @param  UrlGenerator  $urls  The page and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  A fault of the form found here, and a version saved with its audience refused.
     * @param  RefusalsForPeople  $refusals  The words of an audience refused after the version was saved.
     */
    public function __construct(
        private ApiClient $api,
        private PageForm $form,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * Send it, or preview it.
     *
     * @param  Request  $request  The form, with the fields of {@see PageInput} and the idempotency key.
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
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        $fromVersion = FormInput::wholeNumberOf(FormInput::text($request, PageInput::FROM_VERSION)) ?? $page->version;
        if (PageInput::previewing($request)) {
            return $this->form->draw($page, $input, true, $key, $fromVersion);
        }
        $shown = $this->urls->route('admin.pages.show', ['pageId' => $pageId]);
        $change = $input->toChange($page);
        if ($change instanceof ShownRefusal) {
            $this->feedback->refused($change, PageForm::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $version = $input->toVersion($page, $fromVersion);
        if ($version === null && $change === null) {
            return $this->outcome->done($request, $shown, 'Nothing was changed.');
        }
        if ($version === null) {
            $changed = $this->api->changeDocument($pageId, $change);
            if ($changed instanceof Refusal) {
                return $this->outcome->refused($request, $changed, 'changeDocument', PageForm::FORM, $backTo);
            }

            return $this->outcome->done($request, $shown, 'The page was saved.');
        }
        if ($change !== null && ! PageInput::widens($page->audience, $change->audience)) {
            $changed = $this->api->changeDocument($pageId, $change);
            if ($changed instanceof Refusal) {
                $refused = $this->refusals->forPerson($changed, 'changeDocument');
                $this->feedback->refused(new ShownRefusal($refused->code, 'The page was not saved. '.$refused->message, $refused->fields, $refused->permission), PageForm::FORM);
                $request->flashExcept(['_token']);

                return new RedirectResponse($backTo, 303);
            }
            $change = null;
        }
        $published = $this->api->publishDocumentVersion($pageId, $version, $key);
        if ($published instanceof Refusal) {
            return $this->outcome->refused($request, $published, 'publishDocumentVersion', PageForm::FORM, $backTo);
        }
        $done = 'The page was saved as version '.$published->version.'.';
        if ($change !== null) {
            $changed = $this->api->changeDocument($pageId, $change);
            if ($changed instanceof Refusal) {
                $this->feedback->done($done.' Who can read it was not changed.');
                $this->feedback->refused($this->refusals->forPerson($changed, 'changeDocument'));

                return new RedirectResponse($shown, 303);
            }
        }

        return $this->outcome->done($request, $shown, $done);
    }
}
