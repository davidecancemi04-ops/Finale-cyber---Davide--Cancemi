<?php

namespace App\Livewire;

use Livewire\Component;
use App\Services\HttpService;

class LatestNews extends Component
{
    public $selectedApi;
    public $news;

    public function fetchNews()
    {
        $sources = config('news.sources', []);
        $key = $this->selectedApi;

        // Whitelist stretta: solo stringhe che coincidono esattamente con una chiave configurata.
        if (!is_string($key) || !array_key_exists($key, $sources)) {
            $this->news = null;
            $this->addError('selectedApi', 'Selezione non valida: scegli un paese dall\'elenco.');
            return;
        }
        $this->resetErrorBag('selectedApi');

        // L'URL è costruito solo lato server a partire dalla config.
        $url = $sources[$key];
        $apiKey = config('news.api_key');
        if (!empty($apiKey)) {
            $url .= '&apiKey=' . urlencode($apiKey);
        }

        $raw = app(HttpService::class)->getRequest($url);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        $this->news = is_array($decoded)
            ? $decoded
            : ['error' => 'Notizie non disponibili al momento, riprova più tardi.'];
    }

    public function render()
    {
        return view('livewire.latest-news');
    }
}
