<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Demand;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeSessionRequestRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/demand/suggestions/{sessionRequestId}/program`: Set program, from its form
 * ({@see ShowSetProgram}) (`changeSessionRequest`, docs/design.md EVT-17), with the program chosen, and the area
 * chosen where it differs from the suggestion's own, No area sent as none. The
 * Suggestions tab then says "Program set" once; a refusal goes back to the form in the server's words,
 * the choice kept. It goes with the version tag of the suggestion's row as the list drew it ({@see
 * RecordTags}).
 */
final readonly class SetProgram
{
    /** The form's name on its page. */
    public const string FORM = 'setProgram';

    /** The field that carries the suggestion's area as the form was drawn, so only a change is sent. */
    public const string AREA_WAS = 'areaWas';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The tab and the form's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $sessionRequestId  The suggestion.
     */
    public function __invoke(Request $request, string $sessionRequestId): RedirectResponse
    {
        $form = $this->urls->route('admin.demand.suggestions.program', ['sessionRequestId' => $sessionRequestId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeSessionRequest', self::FORM, $form);
        }
        $programId = FormInput::text($request, 'programId');
        $changed = $programId === ''
            ? new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, 'Choose a program.', 'The frontend did not send the form: no program was chosen.', ['programId' => 'Choose a program.'], null, null, null, null, null, null, null, null, null, null, null, null))
            : $this->api->changeSessionRequest($sessionRequestId, new ChangeSessionRequestRequest(programId: $programId, areaId: self::area($request)), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeSessionRequest', self::FORM, $form);
        }

        return $this->outcome->done($request, DemandTabs::asPressedOn($request, $this->urls->route(ShowSessionRequests::SUGGESTIONS)), 'Program set');
    }

    /**
     * The area to send: the one chosen, or none for No area, where it differs from the suggestion's as the form
     * was drawn; left out where it does not, or the form drew no choice.
     *
     * @param  Request  $request  The form's request.
     */
    private static function area(Request $request): string|null|Omitted
    {
        if (! $request->has('areaId')) {
            return Omitted::Field;
        }
        $chosen = FormInput::text($request, 'areaId');
        if ($chosen === FormInput::text($request, self::AREA_WAS)) {
            return Omitted::Field;
        }

        return $chosen === '' ? null : $chosen;
    }
}
