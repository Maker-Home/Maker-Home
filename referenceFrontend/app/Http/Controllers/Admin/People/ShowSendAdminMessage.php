<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/adminMessages/new`: Message (docs/design.md ADM-2), opened from the Messages card
 * of the Messages section of the person's page in a modal, and a page of its own with script off: what to say
 * to the person, sent on the channels they chose ({@see SendAdminMessage}). The person is read for their name.
 * The form carries the idempotency key the page drew ({@see IdempotencyKeys}), so a second press sends once;
 * the operation makes a record and takes no version tag.
 */
final readonly class ShowSendAdminMessage
{
    /** The form's name, for its refusal. */
    public const string FORM = 'adminMessage';

    /** The page's title. */
    public const string TITLE = 'Message';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminAnswers $pages,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $this->access->token();
        $person = $this->pool->readPerson($personId)->answer();
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', self::TITLE);
        }

        return new Response($this->views->make('admin.people.adminMessage', [
            'person' => $person,
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
