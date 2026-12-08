<?php

namespace App\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

class HttpService
{
    protected $client;
    protected $allowedProtocols = ['http', 'https'];
    protected $refererHeader; // Intestazione Referer

    public function __construct(?Client $client = null)
    {
        $this->refererHeader = config('app.url');
        $this->client = $client ?? new Client();
    }

    public function getRequest($url)
    {
        $parsedUrl = parse_url((string) $url);

        // Validate protocol
        if (!in_array($parsedUrl['scheme'] ?? null, $this->allowedProtocols, true)) {
            return 'Protocol not allowed';
        }

        // Validate domain contro la config
        $allowedHosts = config('http.allowed_hosts', []);
        $host = $parsedUrl['host'] ?? null;
        if ($host === null || !array_key_exists($host, $allowedHosts)) {
            return 'Domain not allowed';
        }

        // Nota: il valore 'admin' in config copre sia admin sia superadmin, perché
        // entrambi hanno is_admin=true (es. super.admin@aulab.it ha is_admin=true).
        // Controllo ruolo PRIMA di qualsiasi richiesta
        $requiredRole = $allowedHosts[$host];
        if ($requiredRole !== null && !auth()->user()?->is_admin) {
            abort(403);
        }

        $options = [
            'headers' => ['Referer' => $this->refererHeader],
            'timeout' => 5,
            'connect_timeout' => 3,
            'allow_redirects' => false,
        ];

        try {
            $response = $this->client->request('GET', $url, $options);
            return $response->getBody()->getContents();
        } catch (GuzzleException $e) {
            return 'Something went wrong: ' . $e->getMessage();
        }
    }
}
