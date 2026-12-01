<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\GrantCertificationRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\PersonSections;
use App\Support\Admin\RequirementWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/certifications`: grant the person the path names a certification by
 * hand, with the note of what the check covered (docs/design.md CERT-4, CERT-7, grantCertification). A
 * holder who is due or expired is renewed; one who holds it current is refused in the API's words. The
 * API asks for a recent reauthentication (SEC-59), so the first answer may draw the dialog that confirms it
 * is you over the page, and its one answer sends the kept form again. The form carries the idempotency key
 * its page drew, and the sending after the reauthentication carries the same, so a second press and a
 * retry after an unsure answer each grant once (API-4). Back to the Access section of the person's page, or to the
 * certification's page where the form was opened from there.
 *
 * A grant refused because the person does not meet every requirement (CERT-15) goes back to the form,
 * which then warns of what is missing and offers Grant anyway ({@see ShowGrantCertification}). Grant
 * anyway sends the form again with {@see OVERRIDE} naming the certification it was offered for. The grant
 * is sent with `overrideUnmetRequirements` only where that is the certification sent and the session holds
 * the offer the warning left for this person and that certification ({@see offer()}), so a hand-made first
 * press sends a plain grant. The offer is used once: it goes with the answer, but for a reauthentication
 * asked, after which the kept form is sent again with it. A field not sent is not put back with the form.
 * The server alone decides who may, and a refusal of it goes back to the form in its words. A grant made
 * past them says what it was made without.
 */
final readonly class GrantCertification
{
    /** The form's name on its page. */
    public const string FORM = 'grantCertification';

    /** The hidden field of Grant anyway: the certification the warning of what is missing was drawn for. */
    public const string OVERRIDE = 'overrideUnmetRequirements';

    /** The session key of the offers of Grant anyway: by person's id, the certification the warning was drawn for. */
    private const string OFFERED = 'grantCertificationOffered';

    /** The refusals after which the offer waits on: a reauthentication or the second factor asked, and the form kept to send again. */
    private const array OFFER_WAITS = [RefusalCode::ReauthenticationNeeded, RefusalCode::SecondFactorNeeded];

    /** The hidden field that says the form was opened from the certification's page, to go back there. */
    public const string FROM_CERTIFICATION = 'fromCertification';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The pages to go back to and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  IdempotencyKeys  $keys  A fresh key, where the form sent none.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `certificationId`, `note`, the key, whether it came from the certification's page, and from Grant anyway the certification it was offered for.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $certificationId = FormInput::text($request, 'certificationId');
        $fromCertification = FormInput::ticked($request, self::FROM_CERTIFICATION) && $certificationId !== '';
        $backTo = $this->urls->route('admin.people.certifications.create', ['personId' => $personId] + ($fromCertification ? [ShowGrantCertification::CHOSEN => $certificationId] : OpenedFrom::keptOrSent($request)));
        $offers = self::offers($request->session());
        $override = $certificationId !== '' && FormInput::text($request, self::OVERRIDE) === $certificationId && ($offers[$personId] ?? null) === $certificationId;
        if (! $override) {
            $request->request->remove(self::OVERRIDE);
        }
        $granted = $this->api->grantCertification($personId, new GrantCertificationRequest($certificationId, FormInput::text($request, 'note'), $override ? true : Omitted::Field),
            FormInput::filled($request, IdempotencyKeys::FIELD) ?? $this->keys->forForm($request, self::FORM));
        if (! $granted instanceof Refusal || ! in_array(RefusalCode::tryFrom($granted->error->code), self::OFFER_WAITS, true)) {
            unset($offers[$personId]);
            $request->session()->put(self::OFFERED, $offers);
        }
        if ($granted instanceof Refusal) {
            return $this->outcome->refused($request, $granted, 'grantCertification', self::FORM, $backTo, ['personId' => $personId]);
        }
        $to = $fromCertification
            ? $this->urls->route('admin.certifications.show', ['certificationId' => $granted->certification->id])
            : $this->urls->route('admin.people.show', ['personId' => $personId, ...OpenedFrom::keptOrSent($request)]).'#'.PersonSections::ACCESS;

        $without = RequirementWords::grantedWithout($granted->lastGrant->unmetRequirements);

        return $this->outcome->done($request, $to, $granted->certification->name.' was granted to '.$granted->person->name.'.'.($without === null ? '' : ' '.$without.'.'));
    }

    /**
     * Keep in the session that the warning of what is missing was drawn for this person and certification,
     * so that Grant anyway, once sent, may send the override for them.
     *
     * @param  Session  $session  The browser's session.
     * @param  string  $personId  The person the form grants to.
     * @param  string  $certificationId  The certification the warning names.
     */
    public static function offer(Session $session, string $personId, string $certificationId): void
    {
        $session->put(self::OFFERED, [$personId => $certificationId] + self::offers($session));
    }

    /**
     * The offers the session holds, by person's id.
     *
     * @param  Session  $session  The browser's session.
     * @return array<string, string>
     */
    private static function offers(Session $session): array
    {
        $kept = $session->get(self::OFFERED);

        return is_array($kept) ? array_filter($kept, static fn (mixed $value, int|string $key): bool => is_string($key) && is_string($value), ARRAY_FILTER_USE_BOTH) : [];
    }
}
