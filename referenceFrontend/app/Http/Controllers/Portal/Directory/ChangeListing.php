<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Directory;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeDirectoryListingRequest;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/directory/listing`: choose whether the person is in the directory and what of them shows
 * (docs/design.md DIR-1, `changeDirectoryListing`), each box as the form sent it: a box left clear is
 * no, and the fields' values shown are those ticked. A refusal goes back to the form's own page in the
 * API's words; a choice saved goes to the directory, which says so.
 */
final readonly class ChangeListing
{
    /** The form's name on its page. */
    public const string FORM = 'listing';

    /** The box that lists the person. */
    public const string LISTED_FIELD = 'listed';

    /** The box that shows the photo. */
    public const string PHOTO_FIELD = 'showPhoto';

    /** The box that shows the email address. */
    public const string EMAIL_FIELD = 'showEmail';

    /** The box that shows the certifications. */
    public const string CERTIFICATIONS_FIELD = 'showCertifications';

    /** The boxes of the fields' values shown, each a field's key. */
    public const string FIELDS_FIELD = 'shownFields';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose listing it is.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The directory and the form's own page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('portal.directory.listing.edit');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $listed = FormInput::ticked($request, self::LISTED_FIELD);
        $changed = $this->api->changeDirectoryListing($token->personId, new ChangeDirectoryListingRequest(
            $listed,
            FormInput::ticked($request, self::PHOTO_FIELD),
            FormInput::ticked($request, self::EMAIL_FIELD),
            FormInput::ticked($request, self::CERTIFICATIONS_FIELD),
            array_values(array_unique(FormInput::values($request, self::FIELDS_FIELD))),
        ));
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeDirectoryListing', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('portal.directory'), $changed->listed ? 'Your listing was saved.' : 'You are no longer listed in the directory.');
    }
}
