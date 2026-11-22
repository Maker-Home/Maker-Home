<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Blasts;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\WordingVersion;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/blasts/{blastId}`: one blast (docs/design.md MSG-4, MSG-5, MSG-7, MSG-8, readBlast): its
 * message as written in the main column, and in the side column whom it is sent to and the actions of its
 * status. A draft offers Edit, Preview, a test of each version its channels carry, Send and Delete; a
 * scheduled blast says when and offers Cancel send; a sending one offers Cancel send; each shows its
 * results once its send started. Edit, Preview, the tests and Delete are drawn disabled for a person who
 * may not write blasts, and Send and Cancel send for one who may not send them. A person whose send is
 * limited to some lists sees Send and is refused by the server, in its words (MSG-7): the page does not
 * work out the limit. A blast an announcement holds (`announcementId`) draws Edit, Send, Cancel send and Delete
 * disabled with the server's words for them ({@see BlastWords::OF_ANNOUNCEMENT}) and links to the
 * announcement (MSG-12).
 *
 * Each press acts in place (public/assets/parts.js): Edit's save redraws the head, the message, whom it
 * is sent to and the actions ({@see self::CHANGE}); Preview the actions and the preview under the message
 * ({@see self::PREVIEW}); a test the actions, with its refusal beside its press ({@see self::TEST}); Send's
 * window and Cancel send the head, the actions and the results ({@see self::SEND}). Delete goes on to the
 * list. While the blast is sending its results are read again every {@see self::READ_AGAIN_SECONDS}
 * seconds, redrawing the head and the actions with them, until they read sent or canceled. Each test's
 * form carries an idempotency key of its own ({@see IdempotencyKeys}).
 */
final readonly class ShowBlast
{
    /** The page's title where the API refuses it. */
    public const string TITLE = 'Blast';

    /** The parts Edit's save redraws: the head, the message, whom it goes to, the actions and the preview. */
    public const string CHANGE = 'blastHead blastMessage blastSendTo blastActions blastPreview';

    /** The parts Preview redraws: the actions, where its refusal stands, and the preview. */
    public const string PREVIEW = 'blastActions blastPreview';

    /** The part a test redraws: the actions, where its refusal stands. */
    public const string TEST = 'blastActions';

    /** The parts a send set or canceled redraws: the head, with the status, the actions and the results. */
    public const string SEND = 'blastHead blastActions blastResults';

    /** The parts the results redraw with themselves while they are read again: the head and the actions. */
    public const string RESULTS_WITH = 'blastHead blastActions';

    /** How often the results of a blast that is sending are read again, in seconds. */
    public const int READ_AGAIN_SECONDS = 15;

    /** The name a preview is kept under for the page ({@see PreviewBlast}). */
    public const string PREVIEW_KEPT = 'blastPreview';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  AdminFeedback  $feedback  The last preview.
     * @param  IdempotencyKeys  $keys  The tests' idempotency keys.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private AdminFeedback $feedback,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last form left.
     * @param  string  $blastId  The blast's id, from the path.
     */
    public function __invoke(Request $request, string $blastId): Response
    {
        $blast = $this->api->readBlast($blastId);
        if ($blast instanceof Refusal) {
            return $this->pages->refusedPage($blast, 'readBlast', self::TITLE);
        }
        $testKeys = [];
        foreach (WordingVersion::cases() as $version) {
            $testKeys[$version->value] = $this->keys->forForm($request, SendBlastTest::formOf($version));
        }

        return new Response($this->views->make('admin.blasts.show', [
            'blast' => $blast,
            'mayWrite' => $this->access->holds(PermissionKey::MessagesBlastWrite),
            'maySend' => $this->access->holds(PermissionKey::MessagesBlastSend),
            'testKeys' => $testKeys,
            'preview' => PreviewBlast::shown($this->feedback->kept(self::PREVIEW_KEPT)),
        ])->render());
    }
}
