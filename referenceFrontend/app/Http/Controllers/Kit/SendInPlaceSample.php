<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Enums\KitInPlacePress;
use App\Services\Admin\AdminFeedback;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\InPlaceSamples;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `POST /components/inPlace/{press}`: a press of the kit's parts that act in place (ShowInPlaceParts). It
 * answers as a screen's form answers once the API has (App\Services\Admin\FormOutcome): the change kept
 * in what the samples hold (InPlaceSamples), the sentence that says what was done, and the browser sent
 * back to the page the press was made on; or a refusal kept for the form it answers, and the browser sent
 * back with it. The note's form goes back to its own page when it is refused, and the guests' Fewer and
 * More always go back to their sheet, so each works as a page of its own with script off. The press
 * that fails counts that its route was reached and answers with a fault (500), so a person can see the
 * script never sends it twice; the press of a page's own form says it was sent as a page; the two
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
     * @param  AdminFeedback  $feedback  Where the sentence or the refusal is kept for the next page.
     * @param  UrlGenerator  $urls  The kit's pages.
     */
    public function __construct(
        private InPlaceSamples $samples,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Answer the press.
     *
     * @param  Request  $request  The form.
     * @param  KitInPlacePress  $press  Which press.
     */
    public function __invoke(Request $request, KitInPlacePress $press): RedirectResponse
    {
        $page = $this->urls->route('kit.inPlace');
        $which = (int) FormInput::text($request, self::WHICH);

        return match ($press) {
            KitInPlacePress::CheckIn => $this->checkIn($which, $page),
            KitInPlacePress::Note => $this->note($request, $page),
            KitInPlacePress::Fewer, KitInPlacePress::More => $this->guests($press === KitInPlacePress::More ? 1 : -1),
            KitInPlacePress::Delete => $this->delete($which, $page),
            KitInPlacePress::PutBack => $this->putBack($page),
            KitInPlacePress::Refuse => $this->refused(new ShownRefusal('notRegistered', 'You can\'t check in Sample Person 31: they are not registered for this class. Add them as a walk-in instead.'), ShowInPlaceParts::REFUSED_FORM, $page),
            KitInPlacePress::Lost => $this->lost($page),
            KitInPlacePress::Fail => $this->fail(),
            KitInPlacePress::Plain => $this->done('Sent as a page of its own.', $page),
            KitInPlacePress::First, KitInPlacePress::Second => $this->routeTo($press, $page),
            KitInPlacePress::Hostile => $this->hostile($page),
            KitInPlacePress::Start => $this->done($this->samples->toggleStarted() ? 'Started.' : 'The start is undone.', $page),
            KitInPlacePress::Code => $this->done($this->samples->toggleCode() ? 'The code is shown.' : 'The code is closed.', $page),
            KitInPlacePress::Count => $this->done('Counted '.$this->samples->count().'.', $page),
        };
    }

    /**
     * Check a sample person in, or take it back.
     *
     * @param  int  $number  The person's number.
     * @param  string  $page  The page.
     */
    private function checkIn(int $number, string $page): RedirectResponse
    {
        if ($number < 1 || $number > InPlaceSamples::PEOPLE) {
            return $this->refused(new ShownRefusal('notFound', 'That person is not on the list.'), null, $page);
        }
        $name = InPlaceSamples::name($number);

        return $this->done($this->samples->toggle($number) ? 'Checked in '.$name : $name.' is no longer checked in', $page);
    }

    /**
     * Save the note, or refuse an empty one back to its own page with what was typed.
     *
     * @param  Request  $request  The form.
     * @param  string  $page  The page.
     */
    private function note(Request $request, string $page): RedirectResponse
    {
        $note = trim(FormInput::text($request, self::NOTE));
        if ($note === '') {
            $request->flashExcept(['_token']);

            return $this->refused(new ShownRefusal('malformed', 'Some of what was entered needs another look.', [self::NOTE => 'Write the note.']), self::NOTE_FORM, $this->urls->route('kit.inPlace.note'));
        }
        $this->samples->setNote($note);

        return $this->done('The note was saved.', $page);
    }

    /**
     * One guest more or one fewer, back to the sheet.
     *
     * @param  int  $by  One or minus one.
     */
    private function guests(int $by): RedirectResponse
    {
        $sheet = $this->urls->route('kit.inPlace.guests');
        if (! $this->samples->changeGuests($by)) {
            $words = $by > 0 ? 'You can\'t bring more than '.InPlaceSamples::MOST_GUESTS.' guests.' : 'There are no guests to take away.';

            return $this->refused(new ShownRefusal('outOfRange', $words), self::GUESTS_FORM, $sheet);
        }

        return new RedirectResponse($sheet, 303);
    }

    /**
     * Take a sample file off the list.
     *
     * @param  int  $file  Its place among the files.
     * @param  string  $page  The page.
     */
    private function delete(int $file, string $page): RedirectResponse
    {
        $name = $this->samples->delete($file);

        return $name === null ? $this->refused(new ShownRefusal('notFound', 'That file is already deleted.'), null, $page) : $this->done($name.' was deleted.', $page);
    }

    /**
     * Count one more sending of the press whose answer can be lost.
     *
     * @param  string  $page  The page.
     */
    private function lost(string $page): RedirectResponse
    {
        $this->samples->send();

        return $this->done('Sent.', $page);
    }

    /**
     * Count that the route was reached, then answer with a fault.
     *
     * @throws HttpException Always: the sample's answer is a 500.
     */
    private function fail(): never
    {
        $this->samples->reach();

        throw new HttpException(500);
    }

    /**
     * Keep which of the form's two routes was reached.
     *
     * @param  KitInPlacePress  $press  The first route or the second.
     * @param  string  $page  The page.
     */
    private function routeTo(KitInPlacePress $press, string $page): RedirectResponse
    {
        $this->samples->route($press->value);

        return $this->done($press === KitInPlacePress::First ? 'Sent to the first route.' : 'Sent to the second route.', $page);
    }

    /**
     * Have the next page draw the part with what would run a script.
     *
     * @param  string  $page  The page.
     */
    private function hostile(string $page): RedirectResponse
    {
        $this->feedback->keep(self::HOSTILE, ['drawn' => '1']);

        return $this->done('The part was drawn.', $page);
    }

    /**
     * List every sample file again.
     *
     * @param  string  $page  The page.
     */
    private function putBack(string $page): RedirectResponse
    {
        $this->samples->putBack();

        return $this->done('Every file is back.', $page);
    }

    /**
     * Back to a page that says what was done.
     *
     * @param  string  $sentence  What was done.
     * @param  string  $to  The page.
     */
    private function done(string $sentence, string $to): RedirectResponse
    {
        $this->feedback->done($sentence);

        return new RedirectResponse($to, 303);
    }

    /**
     * Back to a page with a refusal, beside its form or at the page's top.
     *
     * @param  ShownRefusal  $refusal  The refusal.
     * @param  ?string  $form  The form it answers; null for the page's own.
     * @param  string  $to  The page.
     */
    private function refused(ShownRefusal $refusal, ?string $form, string $to): RedirectResponse
    {
        $this->feedback->refused($refusal, $form);

        return new RedirectResponse($to, 303);
    }
}
