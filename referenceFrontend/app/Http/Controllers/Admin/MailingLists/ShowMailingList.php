<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\MailingLists;

use App\ApiClient\ApiClient;
use App\ApiClient\MailingListType;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\MailingListWords;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/mailingLists/{mailingListId}`: one mailing list (docs/design.md MSG-3, MSG-4, MIG-25): its
 * details, with the people a computed list follows in the words of listPeopleSets and the name of the
 * record it names, and its recipients now, each address with its person where it has one, paged in
 * place. A person who may not see who is on a list is told so, and the members are not read.
 *
 * Edit, Take over from the import and Retire are drawn disabled where the person may not manage lists.
 * Edit and Retire are offered while the list is in use and kept here; Take over while the import keeps
 * it, which the page also says above its details. Each redraws the head, with its actions, and the
 * details in place ({@see self::PARTS}).
 */
final readonly class ShowMailingList
{
    /** The parts a change of the list redraws: the head, with its actions and the import's line, and the details. */
    public const string PARTS = 'mailingListHead mailingListDetails';

    /** The part the recipients' pager redraws. */
    public const string RECIPIENTS = 'mailingListRecipients';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  MailingListChoices  $choices  The words of each set of people.
     * @param  RefusalsForPeople  $refusals  A refused read of the recipients, as the card shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private MailingListChoices $choices,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the recipients' cursor.
     * @param  string  $mailingListId  The list's id.
     */
    public function __invoke(Request $request, string $mailingListId): Response
    {
        $list = $this->api->readMailingList($mailingListId);
        if ($list instanceof Refusal) {
            return $this->pages->refusedPage($list, 'readMailingList', 'Mailing list');
        }
        $sets = $list->type === MailingListType::Computed ? $this->choices->sets() : [];
        $members = null;
        if ($this->access->holds(PermissionKey::MessagesMailingListMemberView)) {
            $read = $this->api->listMailingListMembers($mailingListId, FormInput::query($request, 'cursor'));
            $members = $read instanceof Refusal ? $this->refusals->forPerson($read, 'listMailingListMembers') : $read;
        }

        return new Response($this->views->make('admin.mailingLists.show', [
            'list' => $list,
            'people' => MailingListWords::people($list, $sets instanceof ShownRefusal ? [] : $sets),
            'mayManage' => $this->access->holds(PermissionKey::MessagesListManage),
            'members' => $members,
        ])->render());
    }
}
