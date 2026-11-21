<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SetEventPayArrangementRequest;
use App\ApiClient\SetEventPayArrangementRequestAmount;
use App\ApiClient\SetEventPayArrangementRequestShares;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/events/{eventId}/payArrangement`: set how the instructors of one class are paid, in place
 * of its course's (docs/design.md INS-3, setEventPayArrangement), sending the chosen type's fields alone
 * ({@see PayArrangementInput}) and, for a class taught by more than one, each instructor's percent, which
 * the form sends as `shares[personId]` and the API holds to a total of 100. On to the class's page; a field
 * that cannot be read, or the API's refusal, a canceled class or one whose attendance is submitted among
 * them, goes back to the form with what was entered kept.
 */
final readonly class SetEventPayArrangement
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the class's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  MoneyForms  $fields  A field that cannot be sent.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private MoneyForms $fields,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.events.payArrangement.edit', ['eventId' => $eventId]);
        $input = PayArrangementInput::from($request);
        $shares = $this->shares($request);
        $faults = $input->faults + ($shares === null ? ['shares' => 'Enter a whole percent for each instructor.'] : []);
        if ($input->type === null || $shares === null || $faults !== []) {
            return $this->fields->notSent($request, PayArrangementInput::FORM, $backTo, $faults);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setEventPayArrangement', PayArrangementInput::FORM, $backTo);
        }
        $set = $this->api->setEventPayArrangement($eventId, new SetEventPayArrangementRequest(
            $input->type,
            $input->amount === null ? Omitted::Field : new SetEventPayArrangementRequestAmount($input->amount, $input->currency),
            $input->per ?? Omitted::Field,
            $input->hours ?? Omitted::Field,
            $input->percent ?? Omitted::Field,
            $input->materialsFeeCounts ?? Omitted::Field,
            $shares === [] ? Omitted::Field : $shares,
        ), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setEventPayArrangement', PayArrangementInput::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.events.show', ['eventId' => $eventId]), 'Instructor pay saved.');
    }

    /**
     * Each instructor's percent, where the form draws one for each of more than one.
     *
     * @param  Request  $request  The form.
     * @return ?list<SetEventPayArrangementRequestShares> Empty where the form sent no percents, or one alone; null where one is not a whole number.
     */
    private function shares(Request $request): ?array
    {
        $typed = FormInput::named($request, 'shares');
        if (count($typed) < 2) {
            return [];
        }
        $shares = [];
        foreach ($typed as $personId => $percent) {
            $whole = FormInput::wholeNumberOf(trim($percent));
            if ($whole === null) {
                return null;
            }
            $shares[] = new SetEventPayArrangementRequestShares($personId, $whole);
        }

        return $shares;
    }
}
