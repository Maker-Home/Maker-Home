<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Settings;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/organization/logo`: set the organization's logo in place of the one before
 * (docs/design.md OPS-9, `setOrganizationLogo`), from the card The organization on the Settings page. Its
 * bytes go to the API as they came, never redrawn, so a logo's clear background stays clear; the API reads
 * their type from them and refuses a file that is no picture it takes, an SVG or one too large, in its
 * own words, and the frontend keeps nothing of it. A whole file replaces a whole file, so the form
 * carries no idempotency key and no version tag. Back to the Settings page, which says so, or shows the
 * refusal in the card; a file cannot be put back, and nothing else was typed.
 */
final readonly class SetOrganizationLogo
{
    /** The form's name on the Settings page. */
    public const string FORM = 'organizationLogo';

    /** The field of the logo. */
    public const string FILE_FIELD = 'logo';

    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  AdminFeedback  $feedback  The sentence or the refusal for the page.
     * @param  UrlGenerator  $urls  The Settings page.
     * @param  FileUploads  $uploads  The logo, as it arrived.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
        private FileUploads $uploads,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with the logo.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $back = $this->urls->route('admin.settings');
        $upload = $this->uploads->read($request->files->get(self::FILE_FIELD), 'Choose a logo to upload.');
        $set = $upload->fault !== null
            ? new Refusal(new RefusalError(RefusalCode::Malformed->value, $upload->fault,
                'The logo form carried no file that was uploaded whole.', [], null, null, null, null, null, null, null, null, null, null, null, null))
            : $this->api->setOrganizationLogo($upload->bytes);
        if ($set instanceof Refusal) {
            $this->feedback->refused($this->refusals->forPerson($set, 'setOrganizationLogo'), self::FORM);
        } else {
            $this->feedback->done('The logo was set.');
        }

        return new RedirectResponse($back, 303);
    }
}
