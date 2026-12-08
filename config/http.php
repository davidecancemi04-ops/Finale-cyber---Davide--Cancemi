<?php

// host => ruolo richiesto (null = nessun ruolo richiesto)
return [
    'allowed_hosts' => [
        'newsapi.org' => null,
        'internal.finance' => 'admin',
    ],
];
