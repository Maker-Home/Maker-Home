{{--
    The region under a strip of tabs (<x-tabs>) that its tabs switch: what the tab shown draws, from the
    strip down to the end of the page. It is the part tabPanel, which a press on a tab redraws in place
    from the tab's page (public/assets/parts.js), and every page that draws tabs marks it once.
--}}
<div {{ $attributes }} id="tabPanel" data-mh-part>
    {{ $slot }}
</div>
