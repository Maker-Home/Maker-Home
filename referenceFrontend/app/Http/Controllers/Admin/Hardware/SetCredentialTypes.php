<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\AccessCredentialType;
use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetHardwareCredentialTypesRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\HardwareWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/hardware/{hardwareId}/credentialTypes`: set the types of credential a piece of hardware
 * reads (`setHardwareCredentialTypes`, docs/design.md ACC-24), the types ticked sent whole, and go back
 * to the Hardware page, whose list a modal's save redraws in place. Whether the list may be empty is the
 * server's to say. Setting it asks a recent reauthentication: where the API asks for one, the person
 * confirms it is them and the form is sent again. The same list sent twice writes nothing, so the
 * operation takes no idempotency key.
 */
final readonly class SetCredentialTypes
{
    /** The form's name on its page. */
    public const string FORM = 'credentialTypes';

    /** The field of the ticks, one value for each type ticked; Add hardware sends it too. */
    public const string FIELD = 'credentialTypes';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The Hardware page and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `credentialTypes[]` and the tag it was drawn with.
     * @param  string  $hardwareId  The piece's id, from the path.
     */
    public function __invoke(Request $request, string $hardwareId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.hardware.credentialTypes', ['hardwareId' => $hardwareId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setHardwareCredentialTypes', self::FORM, $backTo);
        }
        $set = $this->api->setHardwareCredentialTypes($hardwareId, new SetHardwareCredentialTypesRequest(self::ticked($request)), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setHardwareCredentialTypes', self::FORM, $backTo, ['hardwareId' => $hardwareId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.hardware.index'), $set->name.' reads '.HardwareWords::reads($set).' now.');
    }

    /**
     * The types ticked, each once, in the order of the client's list; a value that is no type is left out.
     *
     * @param  Request  $request  The form.
     * @return list<AccessCredentialType>
     */
    public static function ticked(Request $request): array
    {
        $values = FormInput::values($request, self::FIELD);

        return array_values(array_filter(AccessCredentialType::cases(), static fn (AccessCredentialType $type): bool => in_array($type->value, $values, true)));
    }
}
