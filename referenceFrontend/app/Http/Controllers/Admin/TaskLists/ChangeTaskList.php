<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeTaskListRequest;
use App\ApiClient\Omitted;
use App\ApiClient\PostingMode;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\TaskListKey;
use App\ApiClient\TaskListPostingInput;
use App\ApiClient\TransportDestinationInput;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RefererPage;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/task-lists/{taskListKey}/settings`: change which roles work a task list and where it posts
 * (docs/design.md QUE-3, QUE-4, SLK-6, changeTaskList). The form carries, beside the roles ticked and the
 * posting chosen, the values its page was drawn with, under {@see DRAWN}: each of the two is sent only
 * where it was changed, so a save from a page drawn before another change does not put that change back,
 * and a form with nothing changed calls nothing. A destination is a row with a transport and the destination's
 * name there; a row left empty is no destination, so a refusal of the API's `posting.destinations.N` is marked
 * on the form's row that destination came from. A posting that is not one of the contract's cannot be sent,
 * and is answered here as the API answers a malformed field. A change that gives the task list to no role is
 * first shown on a page of its own that names the task list and says nobody will then see its tasks, and is
 * sent only from there ({@see CONFIRMED}): its work comes by a task list's role alone (QUE-3, D155).
 * changeTaskList asks no reauthentication.
 *
 * The settings open in a modal over the list of task lists and over the task list's own page. Saved, the browser
 * goes back to the one of those the form was sent from, as the request's Referer from this frontend says,
 * with its query, so the modal closes and that page's parts are drawn again in place
 * (public/assets/parts.js); sent from anywhere else, as a page of its own with script off, it comes back
 * to the settings. A refusal is drawn on the settings, in the modal. A press of "+ Add channel" or a
 * row's Remove sent with script off saves nothing and draws the settings again with one row more or one
 * row less ({@see FormOutcome::rowsChanged()}).
 */
final readonly class ChangeTaskList
{
    /** The field under which the form carries the values its page was drawn with. */
    public const string DRAWN = 'drawn';

    /** The form's name on its page. */
    public const string FORM = 'taskListSettings';

    /** The field the confirm sends when the person has seen that the task list goes to no role. */
    public const string CONFIRMED = 'noRoleConfirmed';

    /** The fields of the API's refusal that name a destination by its place in what was sent. */
    private const string PLACE_FIELD = '/^posting\.destinations\.(\d+)(\..*)?$/';

    /**
     * @param  ApiClient  $api  The API.
     * @param  TaskForm  $forms  The task list the path names.
     * @param  UrlGenerator  $urls  The settings page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  Factory  $views  Blade, for the confirm.
     */
    public function __construct(
        private ApiClient $api,
        private TaskForm $forms,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private Factory $views,
    ) {}

    /**
     * Send it, or first show the confirm of a change that gives the task list to no role.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $taskListKey  The task list's key, from the path.
     */
    public function __invoke(Request $request, string $taskListKey): RedirectResponse|Response
    {
        $taskList = $this->forms->taskList($taskListKey);
        $backTo = $this->urls->route('admin.taskLists.settings', ['taskListKey' => $taskList->value]);
        $sentBack = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($sentBack !== null) {
            return $sentBack;
        }
        $mode = PostingMode::tryFrom($request->string('mode')->toString());
        if ($mode === null) {
            $refusal = new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, 'Some of what you entered is not right.', 'The frontend could not send a posting that is not in the list.', ['posting.mode' => 'Choose what the list sends to chat.'], null, null, null, null, null, null, null, null, null, null, null, null));

            return $this->outcome->refused($request, $refusal, 'changeTaskList', self::FORM, $backTo);
        }
        $roleIds = self::roleIds($request->array('roleIds'));
        $rows = self::destinations($request->array('destinations'));
        $posting = new TaskListPostingInput($mode, array_values($rows));
        if ($request->has(self::DRAWN)) {
            $drawnMode = PostingMode::tryFrom($request->string(self::DRAWN.'.mode')->toString());
            $sameRoles = self::roleIds($request->array(self::DRAWN.'.roleIds')) === $roleIds;
            $samePosting = $drawnMode !== null && (new TaskListPostingInput($drawnMode, array_values(self::destinations($request->array(self::DRAWN.'.destinations')))))->toArray() === $posting->toArray();
            $change = new ChangeTaskListRequest($sameRoles ? Omitted::Field : $roleIds, $samePosting ? Omitted::Field : $posting);
        } else {
            $change = new ChangeTaskListRequest($roleIds, $posting);
        }
        $doneTo = $this->doneTo($request, $taskList, $backTo);
        if ($change->toArray() === []) {
            return $this->outcome->done($request, $doneTo, 'Nothing changed');
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeTaskList', self::FORM, $backTo);
        }
        if ($change->roleIds === [] && ! $request->boolean(self::CONFIRMED)) {
            return new Response($this->views->make('admin.taskLists.confirmNoRole', [
                'taskList' => $taskList,
                'mode' => $mode,
                'destinations' => array_values($rows),
                'sent' => self::hidden($request->except(['_token', self::CONFIRMED, RecordTags::FIELD])),
                'etag' => $etag,
            ])->render());
        }
        $changed = $this->api->changeTaskList($taskList, $change, $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, self::onFormRows($changed, array_keys($rows)), 'changeTaskList', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $doneTo, 'Settings saved');
    }

    /**
     * Where a save goes: the list of task lists or the task list's own page, with its query, where the request's
     * Referer is one of them on this frontend ({@see RefererPage}); otherwise the settings.
     *
     * @param  Request  $request  The form's request.
     * @param  TaskListKey  $taskList  The task list.
     * @param  string  $settings  The settings' page.
     */
    private function doneTo(Request $request, TaskListKey $taskList, string $settings): string
    {
        return RefererPage::at($request, $this->urls->route('admin.taskLists.index'), $this->urls->route('admin.taskLists.show', ['taskListKey' => $taskList->value])) ?? $settings;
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
     * The destinations of the rows that are not left empty, in the order of the rows, each by the
     * form's row it was typed in.
     *
     * @param  array<array-key, mixed>  $rows  The field as sent: rows with `pluginId` and `destination`.
     * @return array<array-key, TransportDestinationInput>
     */
    private static function destinations(array $rows): array
    {
        $destinations = [];
        foreach ($rows as $index => $row) {
            $pluginId = is_array($row) && is_string($row['pluginId'] ?? null) ? $row['pluginId'] : '';
            $destination = is_array($row) && is_string($row['destination'] ?? null) ? $row['destination'] : '';
            if ($pluginId !== '' || $destination !== '') {
                $destinations[$index] = new TransportDestinationInput($pluginId, $destination);
            }
        }

        return $destinations;
    }

    /**
     * The form as sent, as the hidden fields that send it again from the confirm.
     *
     * @param  array<array-key, mixed>  $input  The form's fields, or one nested field's.
     * @param  string  $prefix  The nested field's name; empty for the form.
     * @return list<array{name: string, value: string}>
     */
    private static function hidden(array $input, string $prefix = ''): array
    {
        $fields = [];
        foreach ($input as $name => $value) {
            $named = $prefix === '' ? (string) $name : $prefix.'['.$name.']';
            if (is_array($value)) {
                array_push($fields, ...self::hidden($value, $named));
            } elseif (is_string($value)) {
                $fields[] = ['name' => $named, 'value' => $value];
            }
        }

        return $fields;
    }

    /**
     * The API's refusal with each field that names a destination by its place in what was sent named
     * instead by the form's row it came from, where the page marks it.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  list<array-key>  $formRows  The form's row of each destination sent, in the order sent.
     */
    private static function onFormRows(Refusal $refusal, array $formRows): Refusal
    {
        $fields = [];
        foreach ($refusal->error->fields as $field => $words) {
            $field = (string) $field;
            if (preg_match(self::PLACE_FIELD, $field, $parts) === 1 && array_key_exists((int) $parts[1], $formRows)) {
                $field = 'posting.destinations.'.$formRows[(int) $parts[1]].($parts[2] ?? '');
            }
            $fields[$field] = $words;
        }
        $error = $refusal->error;

        return new Refusal(new RefusalError($error->code, $error->message, $error->devMessage, $fields, $error->permission, $error->audience, null, null, null, null, null, null, null, null, null, null));
    }
}
