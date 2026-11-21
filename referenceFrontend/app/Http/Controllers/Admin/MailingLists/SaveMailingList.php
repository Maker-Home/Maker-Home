<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\MailingLists;

use App\ApiClient\ApiClient;
use App\ApiClient\MailingListType;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/mailingLists` and `PATCH /admin/mailingLists/{mailingListId}`: make a mailing list, or
 * change one's name, what it is for and whether the public may ask to join it (docs/design.md MSG-3),
 * from its form ({@see MailingListInput}). A new list goes on to its own page, another record; a change
 * goes back to the list's page, which the modal then redraws in place. A new one's form carries the
 * idempotency key its page drew, so a second press makes no second list. A refusal goes back to the form
 * in the API's words, with what was typed put back.
 */
final readonly class SaveMailingList
{
    /** The form's name on its page. */
    public const string FORM = 'mailingList';

    /**
     * @param  ApiClient  $api  The API.
     * @param  MailingListChoices  $choices  The sets of people, which say the type of record each is chosen with.
     * @param  UrlGenerator  $urls  The list's page and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  A fault of the form found here.
     */
    public function __construct(
        private ApiClient $api,
        private MailingListChoices $choices,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form.
     * @param  ?string  $mailingListId  The list changed, from the path; null for a new one.
     */
    public function __invoke(Request $request, ?string $mailingListId = null): RedirectResponse
    {
        if ($mailingListId !== null) {
            return $this->change($request, $mailingListId);
        }
        $backTo = $this->urls->route('admin.mailingLists.new');
        $sets = $this->choices->sets();
        $create = MailingListInput::toCreate($request, $sets instanceof ShownRefusal ? [] : $sets);
        if ($create instanceof ShownRefusal) {
            $computed = FormInput::text($request, MailingListInput::TYPE) === MailingListType::Computed->value;
            $this->feedback->refused($computed && $sets instanceof ShownRefusal ? $sets : $create, self::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $made = $this->api->createMailingList($create, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createMailingList', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.mailingLists.show', ['mailingListId' => $made->id]), $made->name.' was created.');
    }

    /**
     * Change a list.
     *
     * @param  Request  $request  The form.
     * @param  string  $mailingListId  The list.
     */
    private function change(Request $request, string $mailingListId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.mailingLists.edit', ['mailingListId' => $mailingListId]);
        $list = $this->api->readMailingList($mailingListId);
        if ($list instanceof Refusal) {
            return $this->outcome->refused($request, $list, 'readMailingList', self::FORM, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeMailingList', self::FORM, $backTo);
        }
        $changed = $this->api->changeMailingList($mailingListId, MailingListInput::toChange($request, $list), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeMailingList', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.mailingLists.show', ['mailingListId' => $mailingListId]), $changed->name.' was changed.');
    }
}
