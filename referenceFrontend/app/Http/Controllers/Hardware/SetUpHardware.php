<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use App\Support\Hardware\HardwareApi;
use App\Support\Hardware\HardwareKeys;
use App\Support\Hardware\PresenceWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /hardware/set-up`: check the key pasted or scanned on this browser and keep it (docs/design.md
 * HW-4, HW-13). What was sent may be the key alone or, as the Hardware page's QR code holds it, the key,
 * one space and the server's address: the part before the first space is the key ({@see keyOf()}), and
 * the address is ignored, since the frontend has its own. The key is checked with
 * `readCurrentIntegrationKey`, sent in `MH-Caller-Key` beside the frontend's own key and the browser's
 * address, and never with the token of a person signed in through the browser ({@see HardwareApi}). A key
 * the server takes whose answer names a piece of hardware is kept for this browser ({@see HardwareKeys}),
 * with that hardware's name and type and the key's pace, under a new session id, and the browser goes to
 * the hardware's page. A key whose answer names no hardware is refused here, and any refusal goes back
 * to the set-up page in the server's words beside the field. The key is a secret, so it is never put back
 * (App\Support\SecretFields): the field's name, `credential`, is one of the secret fields.
 */
#[RespondsWith(PageReason::SignInSecret)]
final readonly class SetUpHardware
{
    /** The form's name on its page. */
    public const string FORM = 'setUpHardware';

    /** The field the key is pasted or scanned into, the one public/assets/portal/scan.js fills. */
    public const string FIELD = 'credential';

    /**
     * @param  HardwareApi  $hardware  The client that carries the key, and no person's token.
     * @param  HardwareKeys  $keys  Where the key is kept.
     * @param  FormOutcome  $outcome  Where the browser goes when the API refuses.
     * @param  UrlGenerator  $urls  The addresses the browser is sent to.
     */
    public function __construct(
        private HardwareApi $hardware,
        private HardwareKeys $keys,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Check the key and keep it.
     *
     * @param  Request  $request  The form, with what was pasted or scanned.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $sent = $request->input(self::FIELD);
        $key = self::keyOf(is_string($sent) ? $sent : '');
        if ($key === '') {
            return $this->refusedHere($request, PresenceWords::NO_KEY);
        }
        $current = $this->hardware->client($key)->readCurrentIntegrationKey();
        if ($current instanceof Refusal) {
            return $this->outcome->refused($request, $current, 'readCurrentIntegrationKey', self::FORM, $this->urls->route('hardware.setUp'));
        }
        if ($current->hardware === null) {
            return $this->refusedHere($request, PresenceWords::NOT_A_DEVICE);
        }
        $this->keys->keep($key, $current->hardware, $current->heartbeatIntervalSeconds);

        return new RedirectResponse($this->urls->route('hardware.show'), 303);
    }

    /**
     * The key in what was sent: the part before the first space, with the space around it trimmed.
     *
     * @param  string  $sent  What was pasted or scanned.
     */
    public static function keyOf(#[\SensitiveParameter] string $sent): string
    {
        $trimmed = trim($sent);
        $parts = preg_split('/\s/u', $trimmed, 2);

        return $parts === false ? $trimmed : $parts[0];
    }

    /**
     * Back to the set-up page with a refusal found here, beside the field.
     *
     * @param  Request  $request  The form.
     * @param  string  $words  What the person reads.
     */
    private function refusedHere(Request $request, string $words): RedirectResponse
    {
        return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::InvalidArgument->value, $words, [self::FIELD => $words]), self::FORM, $this->urls->route('hardware.setUp'), []);
    }
}
