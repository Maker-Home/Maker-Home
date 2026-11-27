{{--
    What a page tells its notice (<x-notices>, App\Support\Kit\PageNotices), drawing nothing itself. A
    page writes it before the notice is drawn, so anywhere in the page.

    `faults` is what the last press left as the page's controller built it, from a store of its own (the
    practice class), said in place of what the session holds. `everyRefusal` marks a page that draws no
    form's refusal beside its form, so the notice says a refusal that names a form too.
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
