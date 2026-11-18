<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Pages;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/pages`: create a page from its form (docs/design.md CNT-1, CNT-4, createDocument), as its
 * first version, and go to its page, where its files are added. The form carries the idempotency key its
 * page drew, so a second press creates no second page (API-4). Sent with Preview, nothing is created: the
 * form is drawn again with what was typed, the text shown as members will see it, and the same key. A
 * refusal goes back to the form in the API's words, with what was typed put back.
 */
final readonly class CreatePage
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PageForm  $form  The form, drawn again for Preview.
     * @param  UrlGenerator  $urls  The page made and the form.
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
     * @param  Request  $request  The form, with the fields of {@see PageInput} and the idempotency key.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $input = PageInput::fromRequest($request);
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        if (PageInput::previewing($request)) {
            return $this->form->draw(null, $input, true, $key, null);
        }
        $backTo = $this->urls->route('admin.pages.create');
        $page = $input->toCreate();
        if ($page instanceof ShownRefusal) {
            $this->feedback->refused($page, PageForm::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $made = $this->api->createDocument($page, $key);
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createDocument', PageForm::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.pages.show', ['pageId' => $made->id]), 'The page was created. Add its files here.');
    }
}
