<?php

namespace Elcreator\aAnalytics\Doctor;

use Elcreator\aAnalytics\Support\Config;

/**
 * Asks the site itself, over HTTP, what a browser would get from the collector and the script.
 * The collector gets a body that fails the schema check, so nothing is ever written. Short
 * timeouts, no redirects, no exceptions for HTTP errors; the URLs come from config only.
 *
 * A server behind Cloudflare often reaches itself directly and is shown the origin's own
 * certificate (Origin CA or self-signed), which PHP rightly refuses. Only then the request is
 * repeated without verification and the answer carries `unverified`: the probe asks the site
 * about itself and sends no secret, so there is nothing for a man in the middle to take.
 */
final class Probe
{
    /** cURL errors about the certificate itself: 51 and 60 not trusted, 77 and 83 CA bundle or issuer. */
    private const CERTIFICATE_ERRORS = [51, 60, 77, 83];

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
     * @return array{url: string, status: int, headers: array<string, string>, body: string, unverified?: string}|array{url: string, error: string}|null
     *         null when the site URL is unknown; `unverified` is why the certificate was refused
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

    /** @return array{url: string, status: int, headers: array<string, string>, body: string, unverified?: string}|array{url: string, error: string}|null */
    public static function script(): ?array
    {
        $site = self::siteUrl();

        return $site === null ? null : self::send('GET', $site . Config::scriptPath(), ['headers' => ['User-Agent' => 'aAnalytics-doctor']]);
    }

    private static function send(string $method, string $url, array $options): array
    {
        $result = self::request($method, $url, $options);

        if (!isset($result['certificate'])) {
            return $result;
        }

        $retry = self::request($method, $url, $options + ['verify' => false]);

        return isset($retry['error'])
            ? ['url' => $url, 'error' => $retry['error']]
            : $retry + ['unverified' => $result['certificate']];
    }

    /** One request; `certificate` is set next to `error` when the certificate was the reason. */
    private static function request(string $method, string $url, array $options): array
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
            $result = ['url' => $url, 'error' => $e->getMessage()];
            $context = method_exists($e, 'getHandlerContext') ? $e->getHandlerContext() : [];

            if (in_array((int) ($context['errno'] ?? 0), self::CERTIFICATE_ERRORS, true)) {
                $result['certificate'] = (string) ($context['error'] ?? '') ?: $e->getMessage();
            }

            return $result;
        }
    }
}
