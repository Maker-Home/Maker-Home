<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\DirectorySyncs;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/directory-syncs/{directorySyncId}`: stop a directory sync (docs/design.md SLK-4,
 * removeDirectorySync), sent from Stop syncing's confirm on its row, and go back to the Directory sync
 * page, or to the program's page the confirm was drawn on ({@see DirectorySyncInput::backTo()}), whose list
 * the confirm redraws in place, saying "Stopped syncing {channel}." by the channel's name the confirm
 * carries. The channel and the people in it stay at the chat service, and nobody is added or removed any
 * more. A refusal is drawn at the top of the list, in the API's words.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class RemoveDirectorySync
{
    /** The name its refusal carries, which the list draws inside itself. */
    public const string FORM = 'removeDirectorySync';

    /** The field of a row's Stop syncing that names its sync, so that after a refusal only that row carries the tag that was sent. */
    public const string DIRECTORY_SYNC = 'directorySyncId';

    /** The field of a row's Stop syncing that carries its channel's name, for the done line. */
    public const string CHANNEL_NAME = 'channelName';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The Directory sync page.
     * @param  AdminResponses  $responses  Back to the page, saying it was done.
     * @param  FormOutcome  $outcome  Back to the page with a refusal, named for the list.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private AdminResponses $responses,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The confirm's form.
     * @param  string  $directorySyncId  The directory sync's id, from the path.
     */
    public function __invoke(Request $request, string $directorySyncId): RedirectResponse
    {
        $list = DirectorySyncInput::backTo($request, $this->urls, $this->urls->route('admin.directorySyncs.index'));
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'removeDirectorySync', self::FORM, $list);
        }
        $removed = $this->api->removeDirectorySync($directorySyncId, $etag);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeDirectorySync', self::FORM, $list);
        }

        return $this->responses->to($list);
    }
}
