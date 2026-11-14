<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Services\Admin\AdminFeedback;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /components/modal`: the sample form sent. It answers as an admin form answers once the API has
 * (App\Services\Admin\FormOutcome), so the modal's answer is seen as a real form's is: with no name, a
 * refusal kept for the form's own page and the browser sent back to it with what was typed; with one,
 * the sentence that it was saved, and the browser sent on to the component page. It keeps nothing and
 * calls nothing. It is served where the component page is, and nowhere else (routes/web/kit.php).
 */
final readonly class SaveSampleForm
{
    /**
     * @param  AdminFeedback  $feedback  Where the refusal or the sentence is kept for the next page.
     * @param  UrlGenerator  $urls  The form's page and the component page.
     */
    public function __construct(
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Answer the sending.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        if (trim(FormInput::text($request, 'name')) === '') {
            $this->feedback->refused(new ShownRefusal('malformed', 'Some of what was entered needs another look.', ['name' => 'Give the sample a name.']));
            $request->flashExcept(['_token']);

            return new RedirectResponse($this->urls->route('kit.modal'), 303);
        }
        $this->feedback->done('The sample was saved.');

        return new RedirectResponse($this->urls->route('kit.components'), 303);
    }
}
