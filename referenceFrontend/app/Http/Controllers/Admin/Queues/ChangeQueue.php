<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeQueueRequest;
use App\ApiClient\Omitted;
use App\ApiClient\PostingMode;
use App\ApiClient\QueuePostingInput;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\SharedPlaceInput;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/queues/{queueKey}/settings`: change which roles work a queue and where it posts
 * (docs/design.md QUE-3, QUE-4, SLK-6, changeQueue). The form carries, beside the roles ticked and the
 * posting chosen, the values its page was drawn with, under {@see DRAWN}: each of the two is sent only
 * where it was changed, so a save from a page drawn before another change does not put that change back,
 * and a form with nothing changed calls nothing. A shared place is a row with a transport and the place's
 * name there; a row left empty is no place. A posting that is not one of the contract's cannot be sent,
 * and is answered here as the API answers a malformed field. changeQueue asks no fresh proof.
 */
final readonly class ChangeQueue
{
    /** The field under which the form carries the values its page was drawn with. */
    public const string DRAWN = 'drawn';

    /** The form's name on its page. */
    public const string FORM = 'queueSettings';

    /**
     * @param  ApiClient  $api  The API.
     * @param  QueueItemForm  $forms  The queue the path names.
     * @param  UrlGenerator  $urls  The settings page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private QueueItemForm $forms,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $queueKey  The queue's key, from the path.
     */
    public function __invoke(Request $request, string $queueKey): RedirectResponse
    {
        $queue = $this->forms->queue($queueKey);
        $backTo = $this->urls->route('admin.queues.settings', ['queueKey' => $queue->value]);
        $mode = PostingMode::tryFrom($request->string('mode')->toString());
        if ($mode === null) {
            $refusal = new Refusal(new RefusalError(RefusalCode::Malformed->value, 'Some of what was entered needs another look.', 'The frontend could not send a posting that is not in the list.', ['posting.mode' => 'Choose whether and how the queue posts.'], null));

            return $this->outcome->refused($request, $refusal, 'changeQueue', self::FORM, $backTo);
        }
        $roleIds = self::roleIds($request->array('roleIds'));
        $posting = new QueuePostingInput($mode, self::places($request->array('places')));
        if ($request->has(self::DRAWN)) {
            $drawnMode = PostingMode::tryFrom($request->string(self::DRAWN.'.mode')->toString());
            $sameRoles = self::roleIds($request->array(self::DRAWN.'.roleIds')) === $roleIds;
            $samePosting = $drawnMode !== null && (new QueuePostingInput($drawnMode, self::places($request->array(self::DRAWN.'.places'))))->toArray() === $posting->toArray();
            $change = new ChangeQueueRequest($sameRoles ? Omitted::Field : $roleIds, $samePosting ? Omitted::Field : $posting);
        } else {
            $change = new ChangeQueueRequest($roleIds, $posting);
        }
        if ($change->toArray() === []) {
            return $this->outcome->done($request, $backTo, 'Nothing was changed.');
        }
        $changed = $this->api->changeQueue($queue, $change);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeQueue', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, 'The queue\'s settings were saved.');
    }

    /**
     * The role ids ticked, each once and in order, so that two lists of the same roles compare equal.
     *
     * @param  array<array-key, mixed>  $ticked  The field as sent; what is not an id in it is no role.
     * @return list<string>
     */
    private static function roleIds(array $ticked): array
    {
        $ids = array_values(array_unique(array_filter($ticked, static fn (mixed $id): bool => is_string($id) && $id !== '')));
        sort($ids);

        return $ids;
    }

    /**
     * The shared places of the rows that name both a transport and a place, in the order of the rows.
     *
     * @param  array<array-key, mixed>  $rows  The field as sent: rows with `providerId` and `place`.
     * @return list<SharedPlaceInput>
     */
    private static function places(array $rows): array
    {
        $places = [];
        foreach ($rows as $row) {
            $providerId = is_array($row) && is_string($row['providerId'] ?? null) ? $row['providerId'] : '';
            $place = is_array($row) && is_string($row['place'] ?? null) ? $row['place'] : '';
            if ($providerId !== '' || $place !== '') {
                $places[] = new SharedPlaceInput($providerId, $place);
            }
        }

        return $places;
    }
}
