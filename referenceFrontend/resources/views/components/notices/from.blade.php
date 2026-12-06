{{--
    What a page tells its notice (<x-notices>, App\Support\Kit\PageNotices), drawing nothing itself. A
    page writes it before the notice is drawn, so anywhere in the page.

    `faults` is what the last press left as the page's controller built it, from a store of its own (the
    practice class), said in place of what the session holds. `everyRefusal` marks a page of rows whose
    presses each name their form and draw their refusal in their row, so the notice says a refusal that
    names a form the page did not draw: a row's that is no longer on the page.
--}}
@props(['faults' => null, 'everyRefusal' => false])
@php
    $notices = app(\App\Support\Kit\PageNotices::class);
    if ($faults instanceof \App\Support\Admin\FormFaults) {
        $notices->given($faults);
    }
    if ($everyRefusal === true) {
        $notices->sayEveryRefusal();
    }
@endphp
