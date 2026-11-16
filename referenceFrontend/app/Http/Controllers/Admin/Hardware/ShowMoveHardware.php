<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Places;
use App\Support\Admin\PlaceShown;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/hardware/{hardwareId}/location`: the form that moves a piece of hardware (docs/design.md
 * HW-5): a choice of the tools and areas the person may see that are not retired, or nowhere, with where
 * it is now chosen. The Hardware page opens it in a modal. Moving asks a recent reauthentication, and the person may
 * be asked to confirm it is them.
 */
final readonly class ShowMoveHardware
{
    /**
     * @param  ApiClient  $api  The piece.
     * @param  Places  $places  The tools and areas to choose from.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private Places $places,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $hardwareId  The piece's id, from the path.
     */
    public function __invoke(string $hardwareId): Response
    {
        $piece = $this->api->readHardware($hardwareId);
        if ($piece instanceof Refusal) {
            return $this->pages->refusedPage($piece, 'readHardware', 'Move hardware');
        }
        $choices = [];
        foreach ([HardwareLocationType::Tool, HardwareLocationType::Area] as $type) {
            $places = $this->places->all($type);
            if ($places instanceof Refusal) {
                return $this->pages->refusedPage($places, Places::operation('list', $type), 'Move hardware');
            }
            $choices[$type->value] = array_values(array_filter($places, static fn (PlaceShown $place): bool => ! $place->retired));
        }

        return new Response($this->views->make('admin.hardware.move', ['piece' => $piece, 'tools' => $choices['tool'], 'areas' => $choices['area']])->render());
    }
}
