<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\HardwareLocationType;
use App\ApiClient\HardwareType;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Places;
use App\Support\Admin\AreaTree;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\PlaceShown;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/hardware/new`: the form that adds a piece of hardware (docs/design.md D38, R586, HW-5): its
 * name, its type and where it is, one choice of the areas drawn as their tree with each area's tools
 * beneath it, or nowhere, a form's own page that the Hardware page opens in a modal. The area it belongs
 * to follows from where it is. A tool's or an area's page opens it as Add hardware here, with `location`
 * in the address, which chooses that place to start with. An area's steward is offered their own area and
 * what is inside it alone. Adding asks the person to
 * confirm it is them where no recent confirmation stands, and the set-up code is shown on the whole page that
 * answers. The form carries an idempotency key ({@see IdempotencyKeys}), so a second press adds nothing more.
 */
final readonly class ShowAddHardware
{
    /**
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Places  $places  The tools and areas to choose from.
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
            $choices[$type->value] = $places;
        }

        return new Response($this->views->make('admin.hardware.new', [
            'types' => HardwareType::cases(),
            'idempotencyKey' => $this->keys->forForm($request, AddHardware::FORM),
            'places' => AreaTree::of($choices['area'])->choicesFor(null)->withTools(array_values(array_filter($choices['tool'], static fn (PlaceShown $place): bool => ! $place->retired))),
            'location' => (string) (FormInput::query($request, 'location') ?? ''),
        ])->render());
    }
}
