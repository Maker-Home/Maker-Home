<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\DirectorySyncs;

use App\ApiClient\ApiClient;
use App\ApiClient\DirectorySync;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\MailingLists\MailingListChoices;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\DirectorySyncWords;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/directorySyncs/{directorySyncId}`: save a directory sync's page (docs/design.md SLK-4,
 * changeDirectorySync), the part of the directory it follows, with the version tag the page was drawn with. A
 * form sent as it was drawn sends nothing. The API asks for a recent reauthentication: the form is sent as a
 * page to the page's own address, so the one dialog that confirms it is you is drawn over the page, and its one
 * answer sends this form again as it was typed ({@see FormOutcome::refused()}). Done, the page is drawn again
 * saying "{channel} now follows {directory}."; refused, with the refusal in the API's words and what was typed
 * put back. Where the page was opened from is kept either way.
 */
final readonly class ChangeDirectorySync
{
    /** The form's name on its page. */
    public const string FORM = 'directorySyncChange';

    /** The hidden field of the part of the directory as the form was drawn, as {@see self::drawn()} writes it. */
    public const string DRAWN = 'drawn';

    /**
     * @param  ApiClient  $api  The API.
     * @param  MailingListChoices  $choices  The sets of people, which say the type of record each is chosen with.
     * @param  UrlGenerator  $urls  The directory sync's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private MailingListChoices $choices,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Save it.
     *
     * @param  Request  $request  The form: the set chosen, the record in its field, the part as drawn, and the tag it was drawn with.
     * @param  string  $directorySyncId  The directory sync's id, from the path.
     */
    public function __invoke(Request $request, string $directorySyncId): RedirectResponse
    {
        $page = $this->urls->route('admin.directorySyncs.show', ['directorySyncId' => $directorySyncId, ...OpenedFrom::keptOrSent($request)]);
        $sets = $this->choices->sets();
        if ($sets instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $sets, self::FORM, $page);
        }
        if (DirectorySyncInput::typed($request, $sets) === FormInput::text($request, self::DRAWN)) {
            return $this->outcome->done($request, $page, 'Nothing was changed.');
        }
        $change = DirectorySyncInput::toChange($request, $sets);
        if ($change instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $change, self::FORM, $page);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeDirectorySync', self::FORM, $page);
        }
        $changed = $this->api->changeDirectorySync($directorySyncId, $change, $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeDirectorySync', self::FORM, $page, ['directorySyncId' => $directorySyncId]);
        }

        return $this->outcome->done($request, $page, $changed->channelName.' now follows '.DirectorySyncWords::directory($changed, $sets).'.');
    }

    /**
     * The part of the directory a directory sync follows as its page draws it, written as
     * {@see DirectorySyncInput::typed()} writes what the form sends.
     *
     * @param  DirectorySync  $sync  The directory sync as read.
     */
    public static function drawn(DirectorySync $sync): string
    {
        $set = $sync->peopleSet->set instanceof PeopleSetKey ? $sync->peopleSet->set->value : $sync->peopleSet->set;

        return DirectorySyncInput::written($set, $sync->peopleSet->record?->id);
    }
}
