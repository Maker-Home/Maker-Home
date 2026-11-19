{{--
    What the last form sent left for the top of the page (App\Support\Admin\FormFaults): the sentence
    for an action just done, which the form's answer flashed, and a refusal that named no form, in the
    API's own words. A refusal of one form is drawn beside that form instead. Every page of every face
    that reads FormFaults draws this once. Both are marked data-mh-notice, so where a press redraws the
    page's parts in place (public/assets/parts.js) the sentence is said in the shell's place for notices.
--}}
@if ($faults->done !== null)
    <div class="alert alert-success" role="status" data-mh-notice data-testid="done">{{ $faults->done }}</div>
@endif
@if ($faults->pageRefusal() !== null)
    <x-refusal :refusal="$faults->pageRefusal()" notice />
@endif
