<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\MailingLists;

use App\ApiClient\ApiPool;
use App\ApiClient\MailingListCharge;
use App\ApiClient\MailingListType;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\MailingListWords;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/mailing-lists/{mailingListId}`: one mailing list's page, which is its form (docs/design.md MSG-3,
 * MSG-4, MIG-25, ADM-1, readMailingList), under its head. Opened from the list of mailing lists, whose address
 * its link carries ({@see MailingListList}), it steps through that list (readMailingListNeighbors); opened from
 * another page of the admin screens, Back alone leads there ({@see OpenedFrom}); opened any other way, Back
 * alone leads to Mailing lists.
 *
 * Its first section, Mailing list, holds its own fields, open and filled in, which the head's Save sends
 * ({@see ChangeMailingList}): its name, what it is for, and for a subscribed list whether the public may ask to
 * join it; its type, the people a computed list follows, in the words of listPeopleSets with the name of the
 * record it names, and when it was made are text. A list the import keeps or a retired one draws its fields
 * disabled and has no Save; a person who may not change lists sees them and Save disabled with the kit's
 * words. More holds Delete for a list kept here, and Take over from the import for one the import keeps; a
 * retired one has no More. Its second section, Recipients, holds its recipients now, each address with its
 * person where it has one, paged in place, read only for a person who may see who is on a list, who is
 * otherwise told so.
 */
final readonly class ShowMailingList
{
    /** The page's title where the API refuses it. */
    public const string TITLE = 'Mailing list';

    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'mailingListForm';

    /** The parts Save, Discard, Delete and Take over redraw: the head, with its acts, and the part that holds the form. */
    public const string PARTS = 'mailingListHead mailingListDetails';

    /** The part the recipients' pager redraws. */
    public const string RECIPIENTS = 'mailingListRecipients';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  MailingListChoices  $choices  The words of each set of people.
     * @param  RefusalsForPeople  $refusals  A refused read of the recipients, as the card shows it.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list's address, for Back alone.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private AdminResponses $pages,
        private MailingListChoices $choices,
        private RefusalsForPeople $refusals,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from, the recipients' cursor and what the last sending of a form left.
     * @param  string  $mailingListId  The list's id.
     */
    public function __invoke(Request $request, string $mailingListId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $list = $this->pool->readMailingList($mailingListId)->answer();
        if ($list instanceof Refusal) {
            return $this->pages->refusedPage($list, 'readMailingList', self::TITLE);
        }
        // Once the list is given, the sets of people of a computed one and its members, together.
        $askedSets = $list->type === MailingListType::Computed ? $this->choices->askSets() : null;
        $askedMembers = $this->access->mayCall('listMailingListMembers') ? $this->pool->listMailingListMembers($mailingListId, FormInput::query($request, 'cursor'), returnTotalSize: true) : null;
        $sets = $askedSets === null ? [] : $this->choices->sets($askedSets);
        $members = null;
        if ($askedMembers !== null) {
            $read = $askedMembers->answer();
            $members = $read instanceof Refusal ? $this->refusals->forPerson($read, 'listMailingListMembers') : $read;
        }
        $keptHere = MailingListWords::keptHere($list);
        $mayChange = $this->access->mayCall('changeMailingList');

        return new Response($this->views->make('admin.mailingLists.show', [
            'list' => $list,
            'people' => MailingListWords::people($list, $sets instanceof ShownRefusal ? [] : $sets),
            'members' => $members,
            'keptHere' => $keptHere,
            'imported' => $list->retiredAt === null && $list->inCharge !== MailingListCharge::System,
            'fieldsOpen' => $keptHere && $mayChange,
            'saveWhyOff' => ! $keptHere || $mayChange ? null : NoPermission::WORDS,
            'drawn' => ChangeMailingList::drawn($list),
            'etag' => RecordTags::forForm($request, ChangeMailingList::FORM, $list->etag),
            // The neighbors are read once the list is given, and only where the list of mailing lists opened it.
            'steps' => $this->stepping->steps($request, MailingListList::ROUTE, MailingListList::OPERATION, $mailingListId, 'admin.mailingLists.show', 'mailingListId')
                ?? OpenedFrom::backAlone($request, $this->urls->route(MailingListList::ROUTE), ListMailingLists::TITLE),
            'kept' => OpenedFrom::kept($request),
        ])->render());
    }
}
