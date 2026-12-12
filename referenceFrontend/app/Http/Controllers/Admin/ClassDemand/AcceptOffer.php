<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\AcceptTeachingOfferRequest;
use App\ApiClient\AcceptTeachingOfferRequestAreas;
use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Enums\PageReason;
use App\Http\Controllers\Admin\Events\EventInput;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Events\MeetingAreaRows;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/classDemand/offers/{teachingOfferId}/acceptance`: Accept (`acceptTeachingOffer`,
 * docs/design.md EVT-18, EVT-25), with the key the row or the form drew. For an offer for a class it is
 * sent from the confirm box of its row, with nothing more, and the Offers tab then says "Offer accepted"
 * once. For an offer for a course it is sent from its form ({@see ShowAcceptOffer}): the start chosen
 * among those offered or typed (`start`, and `startsAt` where it is {@see TYPED}), the end typed or left
 * to the course's length, and the areas, each with its part, or none for no place yet (EVT-25); Accept anyway sends the same with the double booking allowed
 * ({@see EventInput::DOUBLE_BOOKING}), as the admin's event form does. The browser then lands on the
 * draft class that was made. A refusal goes back where it was sent from, in the server's words.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class AcceptOffer
{
    /** The choice of the start that says it is typed. */
    public const string TYPED = 'typed';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  OrganizationTime  $time  Reads the moments typed.
     * @param  UrlGenerator  $urls  The tab, the form and the class made.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private OrganizationTime $time,
        private UrlGenerator $urls,
    ) {}

    /**
     * The name of the form that accepts one offer, as its refusal names it.
     *
     * @param  string  $teachingOfferId  The offer.
     */
    public static function form(string $teachingOfferId): string
    {
        return 'acceptOffer-'.$teachingOfferId;
    }

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $teachingOfferId  The offer.
     */
    public function __invoke(Request $request, string $teachingOfferId): RedirectResponse
    {
        $forCourse = FormInput::sent($request, 'start') !== null;
        $backTo = $forCourse
            ? $this->urls->route('admin.classDemand.offers.accept', ['teachingOfferId' => $teachingOfferId])
            : ClassDemandTabs::asPressedOn($request, $this->urls->route('admin.classDemand.offers'));
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'acceptTeachingOffer', self::form($teachingOfferId), $backTo);
        }
        $body = $forCourse ? $this->courseBody($request) : new AcceptTeachingOfferRequest;
        $accepted = $body instanceof Refusal ? $body : $this->api->acceptTeachingOffer($teachingOfferId, $body, $etag, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($accepted instanceof Refusal) {
            return $this->outcome->refused($request, $accepted, 'acceptTeachingOffer', self::form($teachingOfferId), $backTo);
        }
        if ($forCourse && $accepted->event !== null) {
            return $this->outcome->to($this->urls->route('admin.events.show', ['eventId' => $accepted->event->id]));
        }

        return $this->outcome->shown($request, ClassDemandTabs::asPressedOn($request, $this->urls->route('admin.classDemand.offers')), 'offersList');
    }

    /**
     * What the form of an offer for a course asks the server, or the fields it cannot send, each marked.
     *
     * @param  Request  $request  The form's request.
     */
    private function courseBody(Request $request): AcceptTeachingOfferRequest|Refusal
    {
        $faults = [];
        $start = FormInput::text($request, 'start');
        $starts = $start === self::TYPED ? $this->time->fromField(FormInput::text($request, 'startsAt'), 'startsAt') : self::offered($start);
        if ($starts === null) {
            $faults['startsAt'] = 'Choose a start, or give one.';
        }
        $ends = $this->time->fromField(FormInput::text($request, 'endsAt'), 'endsAt');
        foreach ([$starts, $ends] as $read) {
            if ($read instanceof ShownRefusal) {
                $faults = [...$faults, ...$read->fields];
            }
        }
        $areas = MeetingAreaRows::read($request->input('areas'), 'areas', $this->time, static fn (string $areaId, \DateTimeImmutable|Omitted $startsAt, \DateTimeImmutable|Omitted $endsAt): AcceptTeachingOfferRequestAreas => new AcceptTeachingOfferRequestAreas($areaId, $startsAt, $endsAt), $faults);
        if ($areas instanceof ShownRefusal) {
            $faults = [...$faults, ...$areas->fields];
        }
        if ($faults !== [] || ! $starts instanceof \DateTimeImmutable || $ends instanceof ShownRefusal || $areas instanceof ShownRefusal) {
            return new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, 'Some fields aren\'t valid. Check them and try again.', 'The frontend did not send the form: the start is missing or a moment is not a date and time.', $faults, null, null, null, null, null, null, null, null, null, null, null, null));
        }

        return new AcceptTeachingOfferRequest(
            $starts,
            $ends ?? Omitted::Field,
            $areas === [] ? Omitted::Field : $areas,
            FormInput::text($request, EventInput::DOUBLE_BOOKING) === '1' ? true : Omitted::Field,
        );
    }

    /**
     * A start chosen among those offered, as the form sends it: the moment as the API wrote it.
     *
     * @param  string  $value  What the choice sent.
     */
    private static function offered(string $value): ?\DateTimeImmutable
    {
        $read = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $value);

        return $read === false ? null : $read->setTimezone(new \DateTimeZone('UTC'));
    }
}
