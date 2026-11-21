<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Channels;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\ChannelWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/channels/{automaticChannelId}`: delete an automatic channel (docs/design.md SLK-4,
 * deleteAutomaticChannel), sent from the confirm on its row, and go back to the Channels page, or to the
 * course's page the confirm was drawn on ({@see ChannelInput::backTo()}), whose list the confirm redraws in
 * place. The channel and the people in it stay at the chat service, and nobody is added or removed any
 * more. A refusal is drawn at the top of the list, in the API's words.
 */
final readonly class DeleteChannel
{
    /** The name its refusal carries, which the list draws inside itself. */
    public const string FORM = 'deleteAutomaticChannel';

    /** The field of a row's Delete that names its channel, so that after a refusal only that row carries the tag that was sent. */
    public const string CHANNEL = 'automaticChannelId';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The Channels page.
     * @param  AdminAnswers  $answers  Back to the page, saying it was done.
     * @param  FormOutcome  $outcome  Back to the page with a refusal, named for the list.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private AdminAnswers $answers,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The confirm's form.
     * @param  string  $automaticChannelId  The automatic channel's id, from the path.
     */
    public function __invoke(Request $request, string $automaticChannelId): RedirectResponse
    {
        $list = ChannelInput::backTo($request, $this->urls, $this->urls->route('admin.channels.index'));
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'deleteAutomaticChannel', self::FORM, $list);
        }
        $deleted = $this->api->deleteAutomaticChannel($automaticChannelId, $etag);
        if ($deleted instanceof Refusal) {
            return $this->outcome->refused($request, $deleted, 'deleteAutomaticChannel', self::FORM, $list);
        }

        return $this->answers->done($list, ChannelWords::DELETED);
    }
}
