<?php

namespace App\Import\Service;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class YouTubeOEmbed
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
    ) {}

    public function fetchTitle(string $url): ?string
    {
        return $this->fetch($url)['title'] ?? null;
    }

    // title, author_name, thumbnail_url… Empty when YouTube doesn't know, or doesn't answer.
    public function fetch(string $url): array
    {
        try {
            $response = $this->httpClient->request(
                'GET', 'https://www.youtube.com/oembed',
                ['query' => ['format' => 'json', 'url' => $url],
                'timeout' => 2,
                'max_duration' => 2]
            );
            return $response->toArray();
        } catch (ExceptionInterface) {
            return [];
        }
    }
}