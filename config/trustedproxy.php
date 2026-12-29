<?php

$raw = trim((string) env('TRUSTED_PROXIES', ''));

return [
    'proxies' => match ($raw) {
        '' => null,
        '*' => '*',
        default => array_values(array_filter(array_map('trim', explode(',', $raw)))),
    },
];
