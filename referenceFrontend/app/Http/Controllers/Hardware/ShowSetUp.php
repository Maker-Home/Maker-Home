<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware;

use App\Support\Admin\FormFaults;
use App\Support\Hardware\HardwareKeys;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /hardware/set-up`: the page where an admin pastes or scans the key of a browser that is to be
 * hardware (docs/design.md HW-4, HW-13). It is open to anyone, since the key is the credential, and asks
 * the API nothing of its own. Where this browser already keeps a key, it says which hardware it is set up
 * as, with a link to the hardware's page, and draws no form. A refused key is drawn in the server's words
 * beside the field, and the field is empty ({@see SetUpHardware}).
 */
final readonly class ShowSetUp
{
    /**
     * @param  HardwareKeys  $keys  The key this browser keeps.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private HardwareKeys $keys,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        return new Response($this->views->make('hardware.setUp', [
            'setUpAs' => $this->keys->key() !== null ? ($this->keys->name() ?? '') : null,
            'faults' => FormFaults::fromSession($this->session),
            'form' => SetUpHardware::FORM,
            'field' => SetUpHardware::FIELD,
        ])->render());
    }
}
