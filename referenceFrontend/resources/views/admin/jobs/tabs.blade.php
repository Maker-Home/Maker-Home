{{--
    The scheduled tasks' own pages, as a strip of tabs, the one shown marked. A tab switches in place
    (<x-tabs>): each page draws its header as the part tabHead, since the four differ, marks what is under
    the strip with <x-tab-panel>, and loads the same scripts, so no tab needs a script another did not load.
--}}
<x-tabs label="Scheduled task pages" :tabs="['admin.jobs' => 'Schedule', 'admin.jobs.schedulable' => 'Schedule a task', 'admin.jobs.runs' => 'Runs', 'admin.jobs.queue' => 'Background tasks']" class="mb-3" />
