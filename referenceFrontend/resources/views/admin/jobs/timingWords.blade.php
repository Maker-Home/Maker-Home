{{--
    When a built-in job runs, in words. $timing is the API's timing, or null where the API gives none, and $zone
    the organization's time zone.
--}}
{{ \App\Support\Admin\JobWords::timing($timing, $zone) }}
