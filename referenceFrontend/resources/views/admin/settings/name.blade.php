{{--
    A setting's name in words, from its key ($settingKey). The API gives a setting no name of its own; the
    key itself is shown beside it only where it helps an operator.
--}}
{{ \App\Support\Admin\SettingWords::name($settingKey) }}
