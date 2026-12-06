<?php

declare(strict_types=1);

namespace App\Support\Kit;

use App\Support\Admin\FormFaults;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * What the notice of a page says (docs/codingStandards.md, Pages): the sentence a write flashed for what
 * it did, and the refusal it flashed that names no form (App\Support\Admin\FormFaults), drawn once a
 * request by <x-notices>. The first <x-notices> drawn takes them: the box of a form's own page
 * (<x-modal-page>) or of a page that stays in the modal, else the page shell, which is drawn after the
 * page it holds. A refusal the page already drew beside a form (<x-refusal>) is not said again.
 *
 * Where a page's controller built what the last press left itself, from a store of its own (the practice
 * class keeps its presses apart from the real ones), the page hands it over with {@see given()}, and the
 * notice says that in place of what the session holds.
 *
 * A page of rows whose presses each name their form and draw their refusal in their row declares it with
 * {@see sayEveryRefusal()}, and the notice then says a refusal that names a form the page did not draw: a
 * row's that is no longer on the page.
 *
 * It keeps what it knows on the request, so it lasts the one request and is never shared.
 */
final readonly class PageNotices
{
    /** The request's mark that its notices were taken. */
    public const string TAKEN = 'mh.noticesTaken';

    /** The request's list of the refusals the page drew, each by its code and its words. */
    public const string DRAWN = 'mh.refusalsDrawn';

    /** The request's mark that the page draws no form's refusal beside its form. */
    public const string EVERY_REFUSAL = 'mh.noticesSayEveryRefusal';

    /** What the page's controller built the last press left, where it built it itself. */
    public const string GIVEN = 'mh.noticesGiven';

    /**
     * @param  Request  $request  The request the page is drawn for.
     */
    public function __construct(private Request $request) {}

    /**
     * The sentence and the refusal to say, once a request: null where they were taken already or the
     * request has no session. The refusal is left out where the page drew it already, or where it is
     * `drawn`, which the box draws beside its form.
     *
     * @param  ?ShownRefusal  $drawn  A refusal the caller draws itself; null for none.
     * @return ?array{done: ?string, refusal: ?ShownRefusal}
     */
    public function take(?ShownRefusal $drawn = null): ?array
    {
        if ($this->request->attributes->get(self::TAKEN) === true || ! $this->request->hasSession()) {
            return null;
        }
        $this->request->attributes->set(self::TAKEN, true);
        $given = $this->request->attributes->get(self::GIVEN);
        $faults = $given instanceof FormFaults ? $given : FormFaults::fromSession($this->request->session());
        $refusal = $this->request->attributes->get(self::EVERY_REFUSAL) === true ? $faults->refusal : $faults->pageRefusal();
        if ($refusal !== null && ($this->wasDrawn($refusal) || ($drawn !== null && self::same($drawn, $refusal)))) {
            $refusal = null;
        }

        return ['done' => $faults->done, 'refusal' => $refusal];
    }

    /**
     * Say what the page's controller built the last press left, in place of what the session holds.
     *
     * @param  FormFaults  $faults  What the last press left, as the controller built it.
     */
    public function given(FormFaults $faults): void
    {
        $this->request->attributes->set(self::GIVEN, $faults);
    }

    /**
     * Say a refusal that names a form too where the page did not draw it, for a page of rows whose row
     * may be gone when its press comes back.
     */
    public function sayEveryRefusal(): void
    {
        $this->request->attributes->set(self::EVERY_REFUSAL, true);
    }

    /**
     * Note a refusal the page drew, so the notice does not say it again.
     *
     * @param  ShownRefusal  $refusal  The refusal drawn.
     */
    public function drew(ShownRefusal $refusal): void
    {
        $drawn = $this->request->attributes->get(self::DRAWN);
        $this->request->attributes->set(self::DRAWN, [...(is_array($drawn) ? $drawn : []), self::keyOf($refusal)]);
    }

    /**
     * Whether the page drew a refusal already.
     *
     * @param  ShownRefusal  $refusal  The refusal.
     */
    private function wasDrawn(ShownRefusal $refusal): bool
    {
        $drawn = $this->request->attributes->get(self::DRAWN);

        return is_array($drawn) && in_array(self::keyOf($refusal), $drawn, true);
    }

    /**
     * Whether two refusals say the same.
     *
     * @param  ShownRefusal  $one  The one.
     * @param  ShownRefusal  $other  The other.
     */
    private static function same(ShownRefusal $one, ShownRefusal $other): bool
    {
        return self::keyOf($one) === self::keyOf($other);
    }

    /**
     * A refusal's code and words, as one string.
     *
     * @param  ShownRefusal  $refusal  The refusal.
     */
    private static function keyOf(ShownRefusal $refusal): string
    {
        return $refusal->code."\n".$refusal->message;
    }
}
