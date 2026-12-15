<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\ApiClient;
use App\ApiClient\Session;
use App\ApiClient\SessionChangeRequest;
use App\ApiClient\Task;
use App\ApiClient\TaskRecordType;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\ListBars;
use App\Support\Portal\OnItsWayWords;
use App\Support\Sessions\ChangeRequestWords;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * What a task of the list "Requests from instructors" says (docs/design.md QUE-3, EVT-11): what the
 * instructor named at its head asked, move or cancel, and the class with its first day, "Asked to move
 * Router Table, Saturday, March 14."; and where it opens: the request's page, for an admin who may read
 * the requests. The task names only the request, so each request is read by itself
 * (`readSessionChangeRequest`), and each class once (`readSession`) for its first day. Where a request cannot
 * be read, the task says nothing more than the person.
 */
final readonly class ChangeRequestItems
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  Whether the admin may open the request's page.
     * @param  UrlGenerator  $urls  The request's page.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private UrlGenerator $urls,
    ) {}

    /**
     * What each task about a request says, and where it leads: to the request's page, carrying the task list's
     * address, so the page's Back leads to the task list.
     *
     * @param  list<Task>  $items  The page's tasks.
     * @param  array<string, string>  $from  The task list's address, as a field of the link's query ({@see ListBars::from()}); none where it is too long to carry.
     * @return array<string, array{line: ?string, link: ?array{label: string, address: string}}> By the task's id, for the tasks about a request alone.
     */
    public function of(array $items, array $from = []): array
    {
        $about = array_values(array_filter($items, static fn (Task $item): bool => $item->record->type === TaskRecordType::SessionChangeRequest));
        if ($about === []) {
            return [];
        }
        $sessions = [];
        $shown = [];
        foreach ($about as $item) {
            $request = $this->api->readSessionChangeRequest($item->record->id);
            if (! $request instanceof SessionChangeRequest) {
                $shown[$item->id] = ['line' => null, 'link' => null];

                continue;
            }
            $sessionId = $request->session->id;
            if (! array_key_exists($sessionId, $sessions)) {
                $read = $this->api->readSession($sessionId);
                $sessions[$sessionId] = $read instanceof Session ? $read : null;
            }
            $shown[$item->id] = [
                'line' => self::line($request, $sessions[$sessionId]),
                'link' => $this->access->mayCall('readSessionChangeRequest')
                    ? ['label' => 'The request', 'address' => $this->urls->route('admin.sessions.changeRequests.show', ['sessionId' => $sessionId, 'sessionChangeRequestId' => $request->id, ...$from])]
                    : null,
            ];
        }

        return $shown;
    }

    /**
     * The task's line: what was asked, and the class with its first day where the class can be read.
     *
     * @param  SessionChangeRequest  $request  The request.
     * @param  ?Session  $session  Its class; null where it cannot be read.
     */
    private static function line(SessionChangeRequest $request, ?Session $session): ?string
    {
        $verb = ChangeRequestWords::verb($request->type);
        if ($verb === null) {
            return null;
        }

        return 'Asked to '.$verb.' '.$request->session->name.($session === null ? '' : ', '.OnItsWayWords::day($session->startsOn)).'.';
    }
}
