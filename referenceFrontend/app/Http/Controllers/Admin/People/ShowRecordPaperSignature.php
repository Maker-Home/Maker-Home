<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\AgreementList;
use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\MinorSignatures;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /admin/people/{personId}/paperSignatures/new`: the form that records an agreement the person signed
 * on paper, with its scan (docs/design.md AGR-2, AGR-7, recordPaperSignature, setSignatureScan). It is
 * opened from the person's page, in a modal. The agreements to choose from are the API's (listAgreements),
 * read when the form opens; the person is read for their name and, for a person under 18 as their record
 * says it ({@see MinorSignatures::isUnder18()}), the guardians who may have signed for them: such a paper
 * has two parts, the member's and a parent or guardian's. The form carries an idempotency key ({@see IdempotencyKeys}), the one it last
 * sent where that sending's outcome is not known, so a press after an unsure answer records no second
 * signature.
 */
final readonly class ShowRecordPaperSignature
{
    /** The page's title. */
    public const string TITLE = 'Record a paper waiver';

    /** The most agreements offered: the largest page the API gives. */
    private const int AGREEMENTS = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  Makes the agreements' refusal fit to show.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  OrganizationTime  $organization  The time zone today is in.
     * @param  ClockInterface  $clock  Today, which says whether a date of birth is under 18 years ago.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private OrganizationTime $organization,
        private ClockInterface $clock,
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
        $person = $this->api->readPerson($personId);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', self::TITLE);
        }
        $agreements = $this->api->listAgreements(limit: self::AGREEMENTS);

        return new Response($this->views->make('admin.people.paperSignature', [
            'person' => $person,
            'minor' => MinorSignatures::isUnder18($person, \DateTimeImmutable::createFromInterface($this->clock->now()), $this->organization->zone()),
            'agreements' => $agreements instanceof AgreementList ? $agreements->items : [],
            'agreementsRefusal' => $agreements instanceof Refusal ? $this->refusals->forPerson($agreements, 'listAgreements') : null,
            'idempotencyKey' => $this->keys->forForm($request, RecordPaperSignature::FORM),
        ])->render());
    }
}
