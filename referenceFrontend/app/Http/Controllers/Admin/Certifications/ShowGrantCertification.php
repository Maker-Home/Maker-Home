<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\Certification;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/certifications/new`: the form that grants a person a certification by
 * hand (docs/design.md CERT-4, grantCertification): the person (readPerson), the certifications to choose
 * from (listCertifications), those not deleted that may be granted by hand, which the API keeps to the
 * ones the caller's limits reach, and the note of what the one-to-one check covered. Opened from a
 * certification's page with `certificationId` in its query, that one is chosen and the form goes back to
 * that page. Two calls. The form carries an idempotency key ({@see IdempotencyKeys}), the one it last sent
 * where that sending's outcome is not known, so a press after an unsure answer grants once.
 */
final readonly class ShowGrantCertification
{
    /** The page's title. */
    public const string TITLE = 'Grant certification';

    /** The query's name of the certification chosen to start with. */
    public const string CHOSEN = 'certificationId';

    /** How many certifications are offered: the largest page the API gives. */
    private const int CERTIFICATIONS_READ = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  The certifications' refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the certification chosen in its query, and what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $person = $this->api->readPerson($personId);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', self::TITLE);
        }
        $certifications = $this->api->listCertifications(limit: self::CERTIFICATIONS_READ);

        return new Response($this->views->make('admin.certifications.grant', [
            'person' => $person,
            'certifications' => $certifications instanceof Refusal ? [] : array_values(array_filter($certifications->items,
                static fn (Certification $one): bool => $one->retiredAt === null && $one->grantedByHand)),
            'certificationsRefusal' => $certifications instanceof Refusal ? $this->refusals->forPerson($certifications, 'listCertifications') : null,
            'chosen' => FormInput::query($request, self::CHOSEN),
            'idempotencyKey' => $this->keys->forForm($request, GrantCertification::FORM),
        ])->render());
    }
}
