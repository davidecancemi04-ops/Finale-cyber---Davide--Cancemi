<?php

return [
    'sources' => [
        'it' => 'https://newsapi.org/v2/top-headlines?country=it',
        'gb' => 'https://newsapi.org/v2/top-headlines?country=gb',
        'us' => 'https://newsapi.org/v2/top-headlines?country=us',
    ],
    'api_key' => env('NEWSAPI_API_KEY'),
];
