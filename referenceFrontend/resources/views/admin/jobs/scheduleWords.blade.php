{{--
    When a job a person scheduled runs, in words. $schedule is the API's schedule or the text it sent, $runAt
    the time of a job that runs once, and $zone the organization's time zone.
--}}
{{ \App\Support\Admin\JobWords::schedule($schedule, $zone) }}
@if (isset($runAt) && $runAt !== null)
    <div class="small"><x-moment :at="$runAt" /></div>
@endif
