<?php

namespace App\Libraries\Sentiment;

/**
 * Client for POST /sentiment on the charts service (local VADER scoring, nothing leaves the network).
 */
class SentimentClient
{
    private $baseUrl;
    private $token;
    private $timeout;

    public function __construct($baseUrl, $token = '', $timeout = 120)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->token = $token;
        $this->timeout = $timeout;
    }

    public static function fromConfig()
    {
        return new self(config('charts.service_url'), config('charts.service_token'), 120);
    }

    /**
     * @param string[] $texts
     * @return float[] one score (-1..1) per text, in order
     * @throws \RuntimeException
     */
    public function score(array $texts)
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($this->token !== '') {
            $headers[] = 'X-Charts-Token: ' . $this->token;
        }
        $ch = curl_init($this->baseUrl . '/sentiment');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode(['texts' => array_values($texts)], JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $this->timeout,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            throw new \RuntimeException('The charts service could not be reached: ' . $err);
        }
        $json = json_decode($body, true);
        if ($status !== 200 || !isset($json['scores']) || count($json['scores']) !== count($texts)) {
            throw new \RuntimeException('The charts service refused the request (HTTP ' . $status . ').');
        }
        return $json['scores'];
    }
}
