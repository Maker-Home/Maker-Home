<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Enums\KitInPlacePress;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\InPlaceSamples;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /components/in-place/{press}`: a press of the kit's parts that act in place (ShowInPlaceParts). It
 * answers as a screen's form answers once the API has (App\Services\Admin\FormOutcome): the change kept
 * in what the samples hold (InPlaceSamples), and the browser sent back to the page the press was made on,
 * where the part drawn again shows it or the notice says it in one short line; or a refusal kept for the form it answers, and the browser sent
 * back with it. The note's form goes back to its own page when it is refused, and the guests' Fewer and
 * More always go back to their sheet, so each works as a page of its own with script off. The press
 * that fails counts that its route was reached and answers with a fault (500), so a person can see the
 * script never sends it twice; the press of a page's own form is answered as a page; the two
 * buttons of one form keep which route they reached; and the press that draws a part with what would run
 * a script keeps that for the next page alone. It calls no API. It is served where the component page is, and nowhere else (routes/web/kit.php).
 */
final readonly class SendInPlaceSample
{
    /** The form field that names a row or a file by its number. */
    public const string WHICH = 'which';

    /** The field of the note's form. */
    public const string NOTE = 'note';

    /** The note's form, as its refusal names it. */
    public const string NOTE_FORM = 'inPlaceNote';

    /** The guests' sheet's forms, as their refusal names them. */
    public const string GUESTS_FORM = 'inPlaceGuests';

    /** What is kept for the next page alone where the part with what would run a script is drawn. */
    public const string HOSTILE = 'kitInPlaceHostile';

    /**
     * @param  InPlaceSamples  $samples  What the samples hold.
     * @param  FormOutcome  $outcome  Where the sentence or the refusal is kept for the next page.
     * @param  UrlGenerator  $urls  The kit's pages.
     */
    public function __construct(
        private InPlaceSamples $samples,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Answer the press.
     *
     * @param  Request  $request  The form.
     * @param  KitInPlacePress  $press  Which press.
     */
    public function __invoke(Request $request, KitInPlacePress $press): RedirectResponse|Response
    {
        $page = $this->urls->route('kit.inPlace');
        $which = (int) FormInput::text($request, self::WHICH);

        return match ($press) {
            KitInPlacePress::CheckIn => $this->checkIn($request, $which, $page),
            KitInPlacePress::Note => $this->note($request, $page),
            KitInPlacePress::Fewer, KitInPlacePress::More => $this->guests($request, $press === KitInPlacePress::More ? 1 : -1),
            KitInPlacePress::Delete => $this->delete($request, $which, $page),
            KitInPlacePress::PutBack => $this->putBack($request, $page),
            KitInPlacePress::Refuse => $this->outcome->refusedShown($request, new ShownRefusal('notRegistered', 'You can\'t check in Sample Person 31: they are not registered for this class. Add them as a walk-in instead.'), ShowInPlaceParts::REFUSED_FORM, $page, []),
            KitInPlacePress::Lost => $this->lost($request, $page),
            KitInPlacePress::Fail => $this->fail(),
            KitInPlacePress::Plain => $this->outcome->done($request, $page, 'Sample sent'),
            KitInPlacePress::First, KitInPlacePress::Second => $this->routeTo($request, $press, $page),
            KitInPlacePress::Hostile => $this->hostile($request, $page),
            KitInPlacePress::Start => $this->start($request, $page),
            KitInPlacePress::Code => $this->code($request, $page),
        };
    }

    /**
     * Check a sample person in, or take it back, and draw the roster again.
     *
     * @param  Request  $request  The press.
     * @param  int  $number  The person's number.
     * @param  string  $page  The page.
     */
    private function checkIn(Request $request, int $number, string $page): RedirectResponse
    {
        if ($number < 1 || $number > InPlaceSamples::PEOPLE) {
            return $this->outcome->refusedShown($request, new ShownRefusal('notFound', 'That person is not on the list.'), null, $page, []);
        }
        $this->samples->toggle($number);

        return $this->outcome->shown($request, $page, ShowInPlaceParts::ROSTER);
    }

    /** Keep the note, or refuse an empty one beside its field on the note's own page. */
    private function note(Request $request, string $page): RedirectResponse
    {
        $note = trim(FormInput::text($request, self::NOTE));
        if ($note === '') {
            return $this->outcome->refusedShown($request, new ShownRefusal('invalidArgument', 'Some of what was entered needs another look.', [self::NOTE => 'Write the note.']), self::NOTE_FORM, $this->urls->route('kit.inPlace.note'));
        }
        $this->samples->setNote($note);

        return $this->outcome->done($request, $page, 'Note saved');
    }

    /** Count a guest up or down on the guests' sheet, refused past the limit or below none. */
    private function guests(Request $request, int $by): RedirectResponse
    {
        $sheet = $this->urls->route('kit.inPlace.guests');
        if (! $this->samples->changeGuests($by)) {
            $words = $by > 0 ? 'You can\'t bring more than '.InPlaceSamples::MOST_GUESTS.' guests.' : 'There are no guests to take away.';

            return $this->outcome->refusedShown($request, new ShownRefusal('outOfRange', $words), self::GUESTS_FORM, $sheet, []);
        }

        return $this->outcome->to($sheet);
    }

    /** Delete a file of the list and draw the list again, or say it is already gone. */
    private function delete(Request $request, int $file, string $page): RedirectResponse
    {
        return $this->samples->delete($file) === null
            ? $this->outcome->refusedShown($request, new ShownRefusal('notFound', 'That file is already deleted.'), null, $page, [])
            : $this->outcome->shown($request, $page, 'inPlaceFiles');
    }

    /** Count the press whose answer the page is to lose, and answer it. */
    private function lost(Request $request, string $page): RedirectResponse
    {
        $this->samples->send();

        return $this->outcome->done($request, $page, 'Sample sent');
    }

    /** Count the press that fails, and answer it with a fault. */
    private function fail(): Response
    {
        $this->samples->reach();

        return new Response('', 500);
    }

    /** Keep which of the form's two routes the press reached, and draw the pages' part again. */
    private function routeTo(Request $request, KitInPlacePress $press, string $page): RedirectResponse
    {
        $this->samples->route($press->value);

        return $this->outcome->shown($request, $page, 'inPlacePages');
    }

    /** Keep, for the next page alone, that the part is drawn with what would run a script. */
    private function hostile(Request $request, string $page): RedirectResponse
    {
        $this->outcome->keep(self::HOSTILE, ['drawn' => '1']);

        return $this->outcome->shown($request, $page, 'inPlaceHostile');
    }

    /** Put every deleted file back and draw the list again. */
    private function putBack(Request $request, string $page): RedirectResponse
    {
        $this->samples->putBack();

        return $this->outcome->shown($request, $page, 'inPlaceFiles');
    }

    /** Start the sample class, or undo the start, and draw its parts again. */
    private function start(Request $request, string $page): RedirectResponse
    {
        $this->samples->toggleStarted();

        return $this->outcome->shown($request, $page, ShowInPlaceParts::START);
    }

    /** Show the sample code, or close it, and draw its part again. */
    private function code(Request $request, string $page): RedirectResponse
    {
        $this->samples->toggleCode();

        return $this->outcome->shown($request, $page, 'inPlaceCode');
    }
}
