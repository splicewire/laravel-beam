<?php

// Fixture: a package's config file for the `nest` root, holding the child root `nest.inner`'s defaults too, env-bound
// the way `config/beam/tenancy.php` holds `synthetic` (config-sections 13).
return [
    'label' => 'Nest',
    'inner' => [
        'flag' => env('BEAM_FIXTURE_NEST_INNER_FLAG', false),
        'token' => env('BEAM_FIXTURE_NEST_INNER_TOKEN'),
    ],
];
