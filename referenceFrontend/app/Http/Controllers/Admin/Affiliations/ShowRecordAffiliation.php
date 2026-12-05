<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Affiliations;

use App\ApiClient\AffiliationTypeState;
use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/affiliations/new`: Record an affiliation, the form that records an affiliation for a lower
 * price on a person (docs/design.md MEM-23, recordAffiliation), opened in a modal from the Affiliations card of the
 * person's page: the type, from the types not retired, and the day it runs out. The person and the types
 * are read together. The form carries an idempotency key ({@see IdempotencyKeys}), so a press after an
 * unsure answer records no second affiliation.
 */
final readonly class ShowRecordAffiliation
{
    /** The most types offered, one page of the list. */
    private const int TYPES = 200;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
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
        $person = $this->pool->readPerson($personId);
        $types = $this->pool->listAffiliationTypes(state: AffiliationTypeState::Offered, limit: self::TYPES);
        $this->pool->send();
        $read = $person->answer();
        if ($read instanceof Refusal) {
            return $this->pages->refusedPage($read, 'readPerson', 'Record an affiliation');
        }
        $offered = $types->answer();
        if ($offered instanceof Refusal) {
            return $this->pages->refusedPage($offered, 'listAffiliationTypes', 'Record an affiliation');
        }
        $options = [];
        foreach ($offered->items as $type) {
            $options[$type->id] = $type->name;
        }

        return new Response($this->views->make('admin.affiliations.record', [
            'person' => $read,
            'title' => 'Record an affiliation for '.$read->displayName,
            'types' => $options,
            'idempotencyKey' => $this->keys->forForm($request, RecordAffiliation::FORM),
        ])->render());
    }
}
