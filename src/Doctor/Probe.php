<?php

namespace Elcreator\aAnalytics\Doctor;

use Elcreator\aAnalytics\Support\Config;

/**
 * Asks the site itself, over HTTP, what a browser would get from the collector and the script.
 * The collector gets a body that fails the schema check, so nothing is ever written. Short
 * timeouts, no redirects, no exceptions for HTTP errors; the URLs come from config only.
 */
final class Probe
{
    /** Test seam: builds the HTTP client (Guzzle `MockHandler` in tests). */
    public static ?\Closure $client = null;

    /** The site's absolute URL with its base path: `EVO_SITE_URL` (also defined for CLI), else `site_url`. */
    public static function siteUrl(): ?string
    {
        $url = defined('EVO_SITE_URL') ? (string) EVO_SITE_URL : '';

        if (!preg_match('#^https?://#i', $url)) {
            try {
                $url = (string) evo()->getConfig('site_url', '');
            } catch (\Throwable) {
                $url = '';
            }
        }

        return preg_match('#^https?://[^/]+#i', $url) ? rtrim($url, '/') : null;
    }

    /**
     * @return array{url: string, status: int, headers: array<string, string>, body: string}|array{url: string, error: string}|null
     *         null when the site URL is unknown
     */
    public static function collector(): ?array
    {
        $site = self::siteUrl();

        if ($site === null) {
            return null;
        }

        $parts = parse_url($site);
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return self::send('POST', $site . Config::collectorPath(), [
            'headers' => ['Origin' => $origin, 'Content-Type' => 'text/plain', 'User-Agent' => 'aAnalytics-doctor'],
            'body' => 'doctor',
        ]);
    }

    /** @return array{url: string, status: int, headers: array<string, string>, body: string}|array{url: string, error: string}|null */
    public static function script(): ?array
    {
        $site = self::siteUrl();

        return $site === null ? null : self::send('GET', $site . Config::scriptPath(), ['headers' => ['User-Agent' => 'aAnalytics-doctor']]);
    }

    private static function send(string $method, string $url, array $options): array
    {
        try {
            $client = self::$client !== null ? (self::$client)() : (class_exists(\GuzzleHttp\Client::class) ? new \GuzzleHttp\Client() : null);

            if ($client === null) {
                return ['url' => $url, 'error' => 'no HTTP client'];
            }

            $response = $client->request($method, $url, $options + [
                'timeout' => 4,
                'connect_timeout' => 2,
                'http_errors' => false,
                'allow_redirects' => false,
            ]);
            $headers = [];

            foreach ($response->getHeaders() as $name => $values) {
                $headers[strtolower((string) $name)] = implode(', ', (array) $values);
            }

            return ['url' => $url, 'status' => $response->getStatusCode(), 'headers' => $headers, 'body' => substr((string) $response->getBody(), 0, 256)];
        } catch (\Throwable $e) {
            return ['url' => $url, 'error' => $e->getMessage()];
        }
    }
}
