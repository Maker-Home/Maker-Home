{{-- The scheduled tasks' own pages, as a strip of tabs, the one shown marked. --}}
<x-tabs label="Scheduled task pages" :tabs="['admin.jobs' => 'Schedule', 'admin.jobs.schedulable' => 'Schedule a task', 'admin.jobs.runs' => 'Runs', 'admin.jobs.queue' => 'Background tasks']" class="mb-3" />
