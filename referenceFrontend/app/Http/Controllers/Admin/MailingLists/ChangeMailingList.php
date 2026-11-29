<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\MailingLists;

use App\ApiClient\ApiClient;
use App\ApiClient\MailingListType;
use App\ApiClient\MailingListView;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/mailingLists/{mailingListId}`: save a mailing list from its page, which is its form, by the head's
 * Save (docs/design.md MSG-3, changeMailingList), with the version tag the form was drawn with, and go back to
 * its page, which the press redraws in place, keeping where the page was opened from. A form sent as it was
 * drawn (the hidden field {@see self::DRAWN}, as {@see self::drawn()} writes it) calls nothing. Otherwise it
 * reads the list, whose type says whether the public may be asked, and sends its name, what it is for where
 * something is said, and for a subscribed list whether the public may ask to join it
 * ({@see MailingListInput::toChange()}): its type and its people never change. The operation asks no
 * reauthentication. A refusal, one for a list the import keeps and a save made since by someone else among
 * them, goes back to the page in the API's words, with what was typed put back.
 */
final readonly class ChangeMailingList
{
    /** The form's name on its page. */
    public const string FORM = 'mailingListChange';

    /** The hidden field of the fields as the form was drawn, as {@see self::drawn()} writes them. */
    public const string DRAWN = 'drawn';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Save it.
     *
     * @param  Request  $request  The form: `name`, `description`, `openToPublic` for a subscribed list, the
     *                            fields as drawn, and the tag it was drawn with.
     * @param  string  $mailingListId  The list's id, from the path.
     */
    public function __invoke(Request $request, string $mailingListId): RedirectResponse
    {
        $page = $this->urls->route('admin.mailingLists.show', ['mailingListId' => $mailingListId, ...OpenedFrom::kept($request)]);
        if (self::typed($request) === FormInput::text($request, self::DRAWN)) {
            return $this->outcome->done($request, $page, 'Nothing was changed.');
        }
        $list = $this->api->readMailingList($mailingListId);
        if ($list instanceof Refusal) {
            return $this->outcome->refused($request, $list, 'readMailingList', self::FORM, $page);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeMailingList', self::FORM, $page);
        }
        $changed = $this->api->changeMailingList($mailingListId, MailingListInput::toChange($request, $list), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeMailingList', self::FORM, $page);
        }

        return $this->outcome->done($request, $page, $changed->name.' was changed.');
    }

    /**
     * The fields of a list as its page draws them, written as {@see typed()} writes what a form sends: its name,
     * what it is for, and whether the public may ask to join it, which only a subscribed list's page draws.
     *
     * @param  MailingListView  $list  The list as read.
     */
    public static function drawn(MailingListView $list): string
    {
        return self::written($list->name, $list->description, $list->type === MailingListType::Subscribed && $list->openToPublic === true);
    }

    /**
     * What the form sends, written as {@see drawn()} writes the fields as drawn.
     *
     * @param  Request  $request  The form.
     */
    private static function typed(Request $request): string
    {
        return self::written(FormInput::text($request, MailingListInput::NAME), FormInput::text($request, MailingListInput::DESCRIPTION), FormInput::ticked($request, MailingListInput::OPEN_TO_PUBLIC));
    }

    /**
     * The fields written as one text to compare, each without the space at its ends a form never sends, and
     * the description's line breaks as one, since a browser sends a text area's breaks as two characters.
     *
     * @param  string  $name  The name.
     * @param  string  $description  What the list is for.
     * @param  bool  $open  Whether the public may ask to join it.
     */
    private static function written(string $name, string $description, bool $open): string
    {
        return json_encode([trim($name), trim(str_replace("\r\n", "\n", $description)), $open], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
