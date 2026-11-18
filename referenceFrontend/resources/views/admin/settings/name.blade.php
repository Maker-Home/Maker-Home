{{--
    A setting's name in words, from its key ($settingKey), as App\Support\Admin\SettingWords gives it. The
    API gives a setting no name of its own; the key itself is shown beside it only where it helps an
    operator.
--}}
{{ \App\Support\Admin\SettingWords::name($settingKey) }}
