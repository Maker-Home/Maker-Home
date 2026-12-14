<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiPool;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\HardwareType;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\HardwareReads;
use App\Services\Admin\Places;
use App\Support\Admin\AreaTree;
use App\Support\Admin\FormInput;
use App\Support\Admin\HardwareSettingFields;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\PlaceShown;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/hardware/new`: a new piece of hardware's page (docs/design.md D38, R586, HW-5, HW-14, HW-17,
 * D317), under the record head with Back alone to the Hardware page and Create where Save stands, and no More
 * and no Discard. It asks what the piece's page asks, in the same section: its name, its type, the types of
 * credential it reads and where it is, one choice of the areas drawn as their tree with each area's tools
 * beneath it, or nowhere; its Screen, as its type takes one; and the card Settings of its type, each setting
 * at the default its type states. The Screen and the Settings of each type stand in parts of their own,
 * shown and sent only while that type is chosen (public/assets/formFits.js); with script off, those of the
 * type it starts with. The area it belongs to follows from where it is. A tool's or an area's page opens it
 * as New hardware here, with `location` in the address, which chooses that place to start with. An area's
 * steward is offered their own area and what is inside it alone. A setting that names hardware offers the
 * pieces that hold a latch. The Screen is drawn disabled with the kit's sentence for a person who may not
 * set it, and so is a type's Settings. Creating asks the person to confirm it is them where no recent
 * confirmation stands ({@see AddHardware}). The form carries an idempotency key ({@see IdempotencyKeys}), so
 * a second press adds nothing more. Its keys, set up from its page, and its releases wait until it exists.
 */
final readonly class ShowAddHardware
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Places  $places  The tools and areas to choose from.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  HardwareReads  $reads  The hardware a setting may name.
     * @param  UrlGenerator  $urls  The Hardware page, which Back leads to.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private Factory $views,
        private IdempotencyKeys $keys,
        private Places $places,
        private AdminResponses $pages,
        private HardwareReads $reads,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left, and any `location` to start with.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $asked = [];
        foreach ([HardwareLocationType::Tool, HardwareLocationType::Area] as $type) {
            $asked[$type->value] = Places::askAll($this->pool, $type);
        }
        $settingsOpen = $this->access->mayCall('addHardware') && $this->access->mayCall('setHardwareSettings');
        $namesHardware = array_filter(HardwareType::cases(), static fn (HardwareType $type): bool => in_array('hardware', array_column(HardwareSettingFields::ofType($type), 'type'), true)) !== [];
        $askedPieces = $namesHardware && $this->access->mayCall('listHardware') ? $this->reads->askHardware() : null;
        $choices = [];
        foreach ([HardwareLocationType::Tool, HardwareLocationType::Area] as $type) {
            $places = $this->places->allFrom($type, $asked[$type->value]->answer());
            if ($places instanceof Refusal) {
                return $this->pages->refusedPage($places, Places::operation('list', $type), 'New hardware');
            }
            $choices[$type->value] = $places;
        }

        $pieces = $askedPieces === null ? null : $this->reads->hardware($askedPieces);
        $saveWhyOff = $this->access->mayCall('addHardware') ? null : NoPermission::WORDS;

        return new Response($this->views->make('admin.hardware.new', [
            'steps' => Steps::backAlone($this->urls->route('admin.hardware.index'), 'Hardware'),
            'saveWhyOff' => $saveWhyOff,
            'screenOpen' => $saveWhyOff === null && $this->access->mayCall('setHardwareScreen'),
            'settingsOpen' => $settingsOpen,
            'hardwareChoices' => $pieces === null || $pieces instanceof Refusal ? [] : HardwareSettingFields::hardwareChoices($pieces['items'], ''),
            'types' => HardwareType::cases(),
            'idempotencyKey' => $this->keys->forForm($request, AddHardware::FORM),
            'places' => AreaTree::of($choices['area'])->choicesFor(null)->withTools(array_values(array_filter($choices['tool'], static fn (PlaceShown $place): bool => ! $place->retired))),
            'location' => (string) (FormInput::query($request, 'location') ?? ''),
        ])->render());
    }
}
