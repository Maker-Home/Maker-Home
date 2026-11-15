{{--
    A setting's name in words, from its key ($settingKey): `backupKeepCount` reads "Backup keep count", and
    `plugins.mail.key` "Plugins mail key". The API gives a setting no name of its own, so this is the
    nearest a person can read; the key itself is shown beside it only where it helps an operator.
--}}
{{ ucfirst(strtolower(implode(' ', array_map(static fn (string $part): string => \App\Support\Admin\Words::of($part), explode('.', $settingKey))))) }}
