<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeSignInAddressForPersonRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/signInAddress`: an admin who has checked a photo ID against the
 * person in front of them gives the person a new sign-in address, or a first one (docs/design.md MEM-21,
 * D178, MIG-4), by `changeSignInAddressForPerson`, with the type of ID seen. The API asks a reauthentication
 * each time, so the first answer draws the dialog that confirms it is you over the person's page, and
 * its one answer sends the kept form again, with the same idempotency key the page drew, so a repeat is
 * answered with the first result, and the person's version tag the form was drawn with ({@see RecordTags}). A refusal goes back to the form ({@see ShowChangeSignInAddress}) with
 * the server's words. Nothing changes until the change is confirmed from the new address,
 * and the answer is the same whether or not another record signs in with it (SEC-16), so the page says
 * only that a message went.
 */
final readonly class ChangeSignInAddress
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PersonPages  $pages  The person's page.
     * @param  UrlGenerator  $urls  The form's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private PersonPages $pages,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `newAddress`, `idTypeSeen` and `idempotencyKey`.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.people.signInAddress.edit', ['personId' => $personId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeSignInAddressForPerson', ShowChangeSignInAddress::FORM, $backTo);
        }
        $input = new PersonInput($request);
        $changed = $this->api->changeSignInAddressForPerson(
            $personId,
            new ChangeSignInAddressForPersonRequest($input->text('newAddress'), $input->text('idTypeSeen')),
            $etag,
            FormInput::filled($request, 'idempotencyKey'),
        );
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeSignInAddressForPerson', ShowChangeSignInAddress::FORM, $backTo, ['personId' => $personId]);
        }

        return $this->outcome->done($request, $this->pages->person($personId), 'If the new email address can be used, a message was sent to it. The sign-in email changes once the person confirms it from that message.');
    }
}
