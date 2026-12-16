<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\MailingLists;

use App\ApiClient\ApiClient;
use App\ApiClient\MailingListType;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/mailing-lists`: make a mailing list (docs/design.md MSG-3, createMailingList), from New mailing
 * list ({@see MailingListInput::toCreate()}), and go on to its page. The form carries the idempotency key its
 * page drew, so a second press makes no second list. The operation asks no reauthentication. A refusal goes
 * back to New mailing list in the API's words, with what was typed put back.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class SaveMailingList
{
    /** The form's name on its page. */
    public const string FORM = 'mailingList';

    /**
     * @param  ApiClient  $api  The API.
     * @param  MailingListChoices  $choices  The sets of people, which say the type of record each is chosen with.
     * @param  UrlGenerator  $urls  The list's page and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private MailingListChoices $choices,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.mailingLists.new');
        $sets = $this->choices->sets();
        $create = MailingListInput::toCreate($request, $sets instanceof ShownRefusal ? [] : $sets);
        if ($create instanceof ShownRefusal) {
            $computed = FormInput::text($request, MailingListInput::TYPE) === MailingListType::Computed->value;

            return $this->outcome->refusedShown($request, $computed && $sets instanceof ShownRefusal ? $sets : $create, self::FORM, $backTo);
        }
        $made = $this->api->createMailingList($create, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createMailingList', self::FORM, $backTo);
        }

        return $this->outcome->to($this->urls->route('admin.mailingLists.show', ['mailingListId' => $made->id]));
    }
}
