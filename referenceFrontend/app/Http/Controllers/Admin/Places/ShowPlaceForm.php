<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\HardwareLocationType;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Places;
use App\Support\Admin\AreaTree;
use App\Support\Admin\HoursInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\PlaceWords;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/tools/new`, `GET /admin/tools/{toolId}/edit` and the same for areas: the form that adds a
 * tool or an area, or a tool's or an area's one Edit (docs/design.md ACC-29, ACC-16, AGE-4, D284, D285): its
 * name, and for a tool the area it belongs to and its Session and Time limit, for an area the area it is
 * inside and its own address. The areas offered are those the person may see that are not retired, drawn
 * as their tree; an area edited is not offered itself, nor any area inside it. The area an edited place is
 * in now, where the list does not hold it, is offered first, so it stays chosen. A tool's Edit for a person
 * who may not see areas reads no list and draws its area in words, disabled with the kit's sentence, and
 * its save sends none ({@see ChangePlace}). An edit's own fields and its Save are drawn disabled with the
 * kit's sentence for a person who may not manage the tool or the area. An edit also draws the group
 * Age rules, a row for each band the read gave, and, for an area, the group Hours, its rows; each is drawn
 * disabled with the kit's sentence for a person who may not manage the tool or the area, and its save
 * ({@see ChangePlace}) sends it only where it changed. The form carries what each group was drawn with,
 * or, where it is drawn again from what was sent with its tag ({@see RecordTags::keptFromSending()}), what it
 * was sent with as drawn. The list and the place's page open it in a modal, and it is a page of its own with
 * script off. A new one's form carries an idempotency key, so a second press adds nothing more.
 */
final readonly class ShowPlaceForm
{
    /**
     * @param  Places  $places  The record edited, and the choices.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  A new one's idempotency key.
     * @param  AdminFeedback  $feedback  Whether a later call of the last save was refused after an earlier one saved.
     * @param  CurrentPerson  $access  Whether the person may manage the tool or the area.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Places $places,
        private AdminAnswers $pages,
        private IdempotencyKeys $keys,
        private AdminFeedback $feedback,
        private CurrentPerson $access,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $type = PlaceType::of($request);
        $placeId = PlaceType::id($request);
        $title = $placeId === null ? 'Add '.PlaceWords::one($type) : 'Edit '.PlaceWords::one($type);
        $place = $placeId === null ? null : $this->places->read($type, $placeId);
        if ($place instanceof Refusal) {
            return $this->pages->refusedPage($place, Places::operation('read', $type), $title);
        }
        // A tool's Edit for a person who may not see areas draws its area in words, so it reads no list.
        $areas = $place !== null && $type === HardwareLocationType::Tool && ! $this->access->holds(PermissionKey::AccessAreaView)
            ? null : $this->places->all(HardwareLocationType::Area);
        if ($areas instanceof Refusal) {
            return $this->pages->refusedPage($areas, 'listAreas', $title);
        }

        $kept = RecordTags::keptFromSending($request, SavePlace::FORM);
        $drawn = static fn (string $field, string $read): string => $kept && is_string($request->old($field)) ? $request->old($field) : $read;

        return new Response($this->views->make('admin.places.form', [
            'type' => $type,
            'title' => $title,
            'place' => $place,
            'areas' => $areas === null ? null : AreaTree::of($areas)->choicesFor($type === HardwareLocationType::Area ? $placeId : null)->rows,
            'idempotencyKey' => $placeId === null ? $this->keys->forForm($request, SavePlace::FORM) : null,
            'etag' => RecordTags::forForm($request, SavePlace::FORM, $place?->etag),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            'mayManage' => $this->access->holds($type === HardwareLocationType::Area ? PermissionKey::AccessAreaManage : PermissionKey::AccessToolManage),
            'drawnFacts' => $place === null ? null : $drawn(ChangePlace::DRAWN_FACTS, ChangePlace::facts($place, $type)),
            'drawnAgeLines' => $place?->ageLines === null ? null : $drawn(ChangePlace::DRAWN_AGE_LINES, ChangePlace::ageLinesDrawn($place)),
            'drawnHours' => $place?->hours === null ? null : $drawn(ChangePlace::DRAWN_HOURS, HoursInput::drawn($place->hours)),
        ])->render());
    }
}
