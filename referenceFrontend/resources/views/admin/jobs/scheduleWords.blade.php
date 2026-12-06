{{--
    When a task a person scheduled runs, in words ($schedule, the API's Schedule or the text it sent;
    $runAt, the time of a task that runs once; $zone, the organization's time zone), as
    App\Support\Admin\JobWords::schedule() says it.
--}}
{{ \App\Support\Admin\JobWords::schedule($schedule, $zone) }}
@if (isset($runAt) && $runAt !== null)
    <div class="small"><x-moment :at="$runAt" /></div>
@endif
