<?php

/*
 * ART14 / CH5 - sanitizzazione HTML (mews/purifier = HTMLPurifier).
 * Profilo 'articles': elenco chiuso di tag, solo schemi http/https/mailto.
 * La cache di HTMLPurifier sta in storage/app/purifier (ignorata da git).
 */
return [
    'encoding'      => 'UTF-8',
    'finalize'      => true,
    'ignoreNonStrings' => false,
    'cachePath'     => storage_path('app/purifier'),
    'cacheFileMode' => 0755,
    'settings'      => [
        'default' => [
            'HTML.Doctype'             => 'HTML 4.01 Transitional',
            'HTML.Allowed'             => 'p,br,strong,em,ul,ol,li,a[href],h2,h3,blockquote,img[src|alt]',
            'CSS.AllowedProperties'    => '',
            'AutoFormat.RemoveEmpty'   => false,
            'AutoFormat.AutoParagraph' => false,
            'URI.AllowedSchemes'       => ['http' => true, 'https' => true],
        ],
        'articles' => [
            'HTML.Doctype'             => 'HTML 4.01 Transitional',
            'HTML.Allowed'             => 'p,br,strong,em,ul,ol,li,a[href],h2,h3,blockquote,img[src|alt]',
            'CSS.AllowedProperties'    => '',
            'AutoFormat.RemoveEmpty'   => false,
            'AutoFormat.AutoParagraph' => false,
            'URI.AllowedSchemes'       => ['http' => true, 'https' => true, 'mailto' => true],
        ],
    ],
];
