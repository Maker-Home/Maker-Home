<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Enums\KitGroup;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /components/modal`: the sample form sent. It answers as an admin form answers once the API has
 * (App\Services\Admin\FormOutcome), so the modal's answer is seen as a real form's is: with no name, a
 * refusal kept for the form's own page and the browser sent back to it with what was typed; with one,
 * the sentence that it was saved, and the browser sent on to the page of the kit's forms, which opens it. It
 * keeps nothing and calls nothing. It is served where the component pages are, and nowhere else (routes/web/kit.php).
 */
final readonly class SaveSampleForm
{
    /**
     * @param  FormOutcome  $outcome  Where the refusal or the sentence is kept for the next page.
     * @param  UrlGenerator  $urls  The form's page and the page of the kit's forms.
     */
    public function __construct(
        private FormOutcome $outcome,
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
            return $this->outcome->refusedShown($request, new ShownRefusal('invalidArgument', 'Some of what was entered needs another look.', ['name' => 'Give the sample a name.']), null, $this->urls->route('kit.modal'));
        }

        return $this->outcome->done($request, $this->urls->route('kit.group', ['group' => KitGroup::Forms->value]), 'Sample saved');
    }
}
