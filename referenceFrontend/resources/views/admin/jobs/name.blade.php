{{--
    A task's name in words, from its key ($jobKey): the last part of the key, `backups.runBackup` reading
    "Run backup" and a class's name `Jobs\System\PurgeLogEntries` "Purge log entries". The API gives a
    task no name of its own, so this is the nearest a person can read until it does.
--}}
{{ \App\Support\Admin\Words::of((string) preg_replace('/^.*[.\\\\]/', '', $jobKey)) }}
