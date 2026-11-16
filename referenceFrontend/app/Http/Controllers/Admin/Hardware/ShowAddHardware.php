<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\HardwareKind;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\Refusal;
use App\ApiClient\Shop;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Places;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\PlaceShown;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/hardware/new`: the form that adds a piece of hardware (docs/design.md D38, R586, HW-5): its
 * name, its kind, where it is located and the shop it is added for, a form's own page that the Hardware
 * page opens in a modal. A tool's or an area's page opens it as Add hardware here, with `location` in the
 * address, which chooses that place to start with. A shop steward is offered their own shop's alone. Adding asks the person to
 * confirm it is them each time, and the set-up code is shown on the whole page that answers. The form
 * carries an idempotency key ({@see IdempotencyKeys}), so a second press adds nothing more.
 */
final readonly class ShowAddHardware
{
    /**
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Places  $places  The tools, areas and shops to choose from.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     */
    public function __construct(
        private Factory $views,
        private IdempotencyKeys $keys,
        private Places $places,
        private AdminAnswers $pages,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left, and any `location` to start with.
     */
    public function __invoke(Request $request): Response
    {
        $choices = [];
        foreach ([HardwareLocationType::Tool, HardwareLocationType::Area] as $type) {
            $places = $this->places->all($type);
            if ($places instanceof Refusal) {
                return $this->pages->refusedPage($places, Places::operation('list', $type), 'Add hardware');
            }
            $choices[$type->value] = array_values(array_filter($places, static fn (PlaceShown $place): bool => ! $place->retired));
        }
        $shops = $this->places->shops();
        if ($shops instanceof Refusal) {
            return $this->pages->refusedPage($shops, 'listShops', 'Add hardware');
        }

        return new Response($this->views->make('admin.hardware.new', [
            'kinds' => HardwareKind::cases(),
            'idempotencyKey' => $this->keys->forForm($request, AddHardware::FORM),
            'tools' => $choices['tool'],
            'areas' => $choices['area'],
            'shops' => array_values(array_filter($shops, static fn (Shop $shop): bool => $shop->retiredAt === null)),
            'location' => (string) (FormInput::query($request, 'location') ?? ''),
        ])->render());
    }
}
