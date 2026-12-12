<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Broadcasts;

use App\ApiClient\ApiPool;
use App\ApiClient\BroadcastStatus;
use App\ApiClient\Refusal;
use App\ApiClient\WordingVersion;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\RecordTags;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/broadcasts/{broadcastId}`: one broadcast's page, which is its form while it is a draft (docs/design.md
 * MSG-4, MSG-5, MSG-7, MSG-8, ADM-1, readBroadcast), under its head. Opened from the list of broadcasts, whose
 * address its link carries ({@see BroadcastsList}), it steps through that list under its status
 * (readBroadcastNeighbors); opened from another page of the admin screens, as an announcement's or a person's,
 * Back alone leads there ({@see OpenedFrom}); opened any other way, Back alone leads to Broadcasts.
 *
 * Its sections Message and Send to hold the broadcast's own fields ({@see BroadcastFormChoices}, read only where
 * they are open), which the head's Save writes ({@see ChangeBroadcast}) and which send nothing. They are open on a
 * draft for a person who may change broadcasts; a person who may not sees them and Save disabled with the kit's
 * words. A draft an announcement holds (`announcementId`), and a broadcast whose send is set, under way, done or
 * stopped, draws them disabled and has no Save. After the form stand Preview, once it was pressed, and Results,
 * once the send started, as read when the page was loaded, with each chat channel's post and its state.
 *
 * A draft's More holds Preview and a test of each version its channels carry, which use the saved text, Send,
 * which opens the window that sends, and Delete. A scheduled or sending broadcast's one act, Cancel send, stands
 * where Save would. Each is drawn disabled where the person may not make its call, and Send, Delete and Cancel
 * send with the server's words where an announcement holds the broadcast ({@see BroadcastWords::OF_ANNOUNCEMENT}).
 * A person whose send is limited to some lists sees Send and is refused by the server, in its words (MSG-7).
 * Each test's form carries an idempotency key of its own ({@see IdempotencyKeys}).
 */
final readonly class ShowBroadcast
{
    /** The page's title where the API refuses it. */
    public const string TITLE = 'Broadcast';

    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'broadcastForm';

    /** The head of the page, a part of it. */
    public const string HEAD = 'broadcastHead';

    /** The parts Save and Discard redraw: the head and the part that holds the form. */
    public const string SAVE = self::HEAD.' broadcastDetails';

    /** The parts Preview redraws: the head, whose links name the preview, and the preview. */
    public const string PREVIEW = self::HEAD.' broadcastPreview';

    /**
     * The parts a test redraws, the same as Send's: it sends the saved text, so the page asks first where the form
     * holds changes not saved, and the form is drawn again from the broadcast as it was tested. Its sentence and
     * its refusal are the page's notices.
     */
    public const string TEST = self::SEND;

    /**
     * The parts a send set or canceled redraws: the head, the part that holds the form, which it freezes or opens
     * again with the broadcast's new version tag, the page asking first where the form holds changes not saved,
     * and the results.
     */
    public const string SEND = self::HEAD.' broadcastDetails broadcastResults';

    /** The name a preview is kept under for the page ({@see PreviewBroadcast}). */
    public const string PREVIEW_KEPT = 'broadcastPreview';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  AdminFeedback  $feedback  The last preview.
     * @param  IdempotencyKeys  $keys  The tests' idempotency keys.
     * @param  CurrentPerson  $person  Whether the person may change broadcasts.
     * @param  BroadcastFormChoices  $choices  The mailing lists and the chat services the open fields choose from.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list's address, for Back alone.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $pages,
        private AdminFeedback $feedback,
        private IdempotencyKeys $keys,
        private CurrentPerson $person,
        private BroadcastFormChoices $choices,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from and what the last form left.
     * @param  string  $broadcastId  The broadcast's id, from the path.
     */
    public function __invoke(Request $request, string $broadcastId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->person->token();
        $broadcast = $this->pool->readBroadcast($broadcastId)->answer();
        if ($broadcast instanceof Refusal) {
            return $this->pages->refusedPage($broadcast, 'readBroadcast', self::TITLE);
        }
        $status = $broadcast->status instanceof BroadcastStatus ? $broadcast->status : BroadcastStatus::tryFrom($broadcast->status);
        $editable = $status === BroadcastStatus::Draft && $broadcast->announcementId === null;
        $mayChange = $this->person->mayCall('changeBroadcast');
        $fieldsOpen = $editable && $mayChange;
        $choices = $fieldsOpen ? $this->choices->read() : ['lists' => null, 'transports' => null];
        $testKeys = [];
        foreach (WordingVersion::cases() as $version) {
            $testKeys[$version->value] = $this->keys->forForm($request, SendBroadcastTest::formOf($version));
        }

        return new Response($this->views->make('admin.broadcasts.show', [
            ...$choices,
            'broadcast' => $broadcast,
            'status' => $status,
            'editable' => $editable,
            'fieldsOpen' => $fieldsOpen,
            'saveWhyOff' => $editable && ! $mayChange ? NoPermission::WORDS : null,
            'drawn' => BroadcastInput::drawn($broadcast, $choices['lists'] !== null),
            'etag' => RecordTags::forForm($request, ChangeBroadcast::FORM, $broadcast->etag),
            'testKeys' => $testKeys,
            'preview' => PreviewBroadcast::shown($this->feedback->kept(self::PREVIEW_KEPT)),
            // The neighbors are read once the broadcast is given, and only where the list of broadcasts opened it.
            'steps' => $this->stepping->steps($request, BroadcastsList::ROUTE, BroadcastsList::OPERATION, $broadcastId, 'admin.broadcasts.show', 'broadcastId')
                ?? OpenedFrom::backAlone($request, $this->urls->route(BroadcastsList::ROUTE), ListBroadcasts::TITLE),
            'kept' => OpenedFrom::kept($request),
        ])->render());
    }
}
