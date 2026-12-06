{{--
    When a built-in task runs, in words ($timing, the API's ScheduledJobTiming, or null where the API
    gives none; $zone, the organization's time zone), as App\Support\Admin\JobWords::timing() says it.
--}}
{{ \App\Support\Admin\JobWords::timing($timing, $zone) }}
