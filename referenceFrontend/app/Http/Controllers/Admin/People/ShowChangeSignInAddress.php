<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/sign-in-address/new`: the form that gives a person a new sign-in address,
 * or a first one, after an admin has checked a photo ID (docs/design.md MEM-21, D178), opened from the
 * Sign-in card in a modal and a page of its own with script off. Its title is Add sign-in email where the
 * read says the person has none, and Change email otherwise. It carries an idempotency key
 * ({@see IdempotencyKeys}), the one it last sent where that sending's outcome is not known, so a press
 * after an unsure answer is answered with the first ({@see ChangeSignInAddress}). It sends no version tag:
 * the change makes a request to confirm and changes nothing of the person until it is confirmed.
 */
final readonly class ShowChangeSignInAddress
{
    /** The form's name, for its idempotency key and its refusal. */
    public const string FORM = 'signInAddress';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  CurrentPerson  $access  What the admin may do, which says whether the form points to the Sign-ins and tokens card.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $pages,
        private IdempotencyKeys $keys,
        private CurrentPerson $access,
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
            return $this->pages->refusedPage($person, 'readPerson', 'Change email');
        }

        return new Response($this->views->make('admin.people.signInAddress', [
            'person' => $person,
            'title' => $person->secondFactorSetUp !== null && $person->signInAddress === null ? 'Add sign-in email' : 'Change email',
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
            'signInsRevocable' => PersonSignIns::revocableBy($this->access, $person->id),
        ])->render());
    }
}
