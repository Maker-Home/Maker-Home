<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\IdentityDocuments;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/identity-checks/new`: Check ID, the form that records a check of a person's
 * identity document (docs/design.md MEM-13, MEM-18, recordIdentityCheck), opened in a modal from the ID
 * check card of the person's page. The person is read for their names and whether their legal name is
 * locked. The form carries an idempotency key ({@see IdempotencyKeys}), the one it last sent where that
 * sending's outcome is not known, so a press after an unsure answer records no second check.
 */
final readonly class ShowRecordIdentityCheck
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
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
            return $this->pages->refusedPage($person, 'readPerson', 'Check ID');
        }

        return new Response($this->views->make('admin.people.identityCheck', [
            'person' => $person,
            'title' => 'Check '.$person->displayName.'\'s ID',
            'types' => IdentityDocuments::all(),
            'idempotencyKey' => $this->keys->forForm($request, RecordIdentityCheck::FORM),
        ])->render());
    }
}
