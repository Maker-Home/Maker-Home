<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Support\Kit\FileUploads;
use App\Support\Portal\ChoicesRefusals;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/profile/photo`: keep the picture chosen as the person's photo, in place of the one they
 * had (docs/design.md MEM-13, DIR-1, `setPersonPhoto`). Its bytes go to the API as they came, which reads
 * their type from them and refuses a file that is no picture it takes, or too large, in its own words;
 * the frontend keeps nothing of it. A refusal goes back to the form's own page; nothing typed is put back,
 * since a file cannot be. A photo kept goes to the profile, which shows it.
 */
final readonly class SetPhoto
{
    /** The form's name on its page. */
    public const string FORM = 'photo';

    /** The field of the picture. */
    public const string FILE_FIELD = 'photo';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose photo it is.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  AdminFeedback  $feedback  The sentence or the refusal for the page.
     * @param  UrlGenerator  $urls  The profile and the form's own page.
     * @param  FileUploads  $uploads  The picture, as it arrived.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private RefusalsForPeople $refusals,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
        private FileUploads $uploads,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request, with the picture.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->refused($token ?? PortalRefusals::unreadable(), 'readCurrentToken');
        }
        $file = $request->files->get(self::FILE_FIELD);
        $upload = $this->uploads->read($file, ChoicesRefusals::NO_PHOTO);
        if ($upload->fault !== null) {
            return $this->refused(ChoicesRefusals::noPhoto($upload->fault), 'setPersonPhoto');
        }
        $kept = $this->api->setPersonPhoto($token->personId, $upload->bytes);
        if ($kept instanceof Refusal) {
            return $this->refused($kept, 'setPersonPhoto');
        }
        $this->feedback->done('Your photo was saved.');

        return new RedirectResponse($this->urls->route('portal.profile'), 303);
    }

    /**
     * Back to the form's own page, with the refusal beside the form.
     *
     * @param  Refusal  $refusal  The refusal.
     * @param  string  $operation  The operation refused, for the log.
     */
    private function refused(Refusal $refusal, string $operation): RedirectResponse
    {
        $this->feedback->refused($this->refusals->forPerson($refusal, $operation), self::FORM);

        return new RedirectResponse($this->urls->route('portal.profile.photo.edit'), 303);
    }
}
