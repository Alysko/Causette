<?php

declare(strict_types=1);

namespace Causette\Messaging;

use Closure;

final class PreviewHttp
{
    public static function url(string $url): ?string
    {
        $url = explode('#', $url, 2)[0];
        if (strlen($url) > 2048 || preg_match('~[^\x21-\x7e]|[\\\\<>"\x27]~', $url)
            || !preg_match('~\A(https?)://([a-z0-9.-]+)(?::([0-9]+))?(?=[/?]|$)~i', $url, $parts)
            || filter_var($url, FILTER_VALIDATE_URL) === false
        ) {
            return null;
        }
        $scheme = strtolower($parts[1]);
        $host = strtolower($parts[2]);
        if ((isset($parts[3]) && $parts[3] !== ($scheme === 'https' ? '443' : '80'))
            || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !preg_match('/\.[a-z][a-z0-9-]*\z/', $host)
            || preg_match('/\.(?:localhost|local|internal|onion|home|lan|test|invalid|example)\z/', $host)
            || (defined('CAUSETTE_CANONICAL_URL') && $host === strtolower((string)parse_url(CAUSETTE_CANONICAL_URL, PHP_URL_HOST)))
        ) {
            return null;
        }
        return $scheme . '://' . $host . substr($url, strlen($parts[1]) + 3 + strlen($parts[2]));
    }

    public static function relative(string $base, string $reference): ?string
    {
        $reference = trim($reference);
        if ($reference === '' || $reference[0] === '#') {
            return null;
        }
        if (preg_match('/\A[a-z][a-z0-9+.-]*:/i', $reference)) {
            return self::url($reference);
        }
        $parts = parse_url($base);
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($reference, '//')) {
            return self::url($parts['scheme'] . ':' . $reference);
        }
        $path = $parts['path'] ?? '/';
        if ($reference[0] === '?') {
            return self::url($origin . $path . $reference);
        }
        $directory = substr($path, 0, strrpos($path, '/') + 1);
        return self::url($origin . ($reference[0] === '/' ? '' : $directory) . $reference);
    }

    public static function resolve(string $host, ?Closure $lookup = null): ?string
    {
        $lookup ??= static fn(string $name): array|false => @dns_get_record($name . '.', DNS_A | DNS_AAAA);
        $records = $lookup($host);
        if (!is_array($records) || count($records) > 24) {
            return null;
        }
        $ipv4 = $ipv6 = null;
        foreach ($records as $record) {
            if (($record['type'] ?? null) === 'CNAME') {
                continue;
            }
            $type = $record['type'] ?? null;
            if ($type !== 'A' && $type !== 'AAAA') {
                return null;
            }
            $v4 = $type === 'A';
            $address = $record[$v4 ? 'ip' : 'ipv6'] ?? '';
            if (!self::publicAddress($address, $v4)) {
                return null;
            }
            if ($v4) {
                $ipv4 ??= $address;
            } else {
                $ipv6 ??= $address;
            }
        }
        return $ipv4 ?? $ipv6;
    }

    private static function publicAddress(string $address, bool $ipv4): bool
    {
        $family = $ipv4 ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6;
        if (filter_var($address, FILTER_VALIDATE_IP, $family | FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        $packed = inet_pton($address);
        if ($ipv4) {
            return ord($packed[0]) < 224 && !str_starts_with($packed, "\xc0\x00\x00");
        }
        $prefix = unpack('n', $packed)[1];
        return ($prefix & 0xe000) === 0x2000 && !in_array($prefix, [0x2002, 0x3fff], true)
            && ($prefix !== 0x2001 || ord($packed[2]) >= 2);
    }

    public static function fetch(string $url, string $kind, int $deadline): ?array
    {
        if (!function_exists('curl_init') || !function_exists('dns_get_record')) {
            return null;
        }
        [$acceptable, $limit] = match ($kind) {
            'html' => [['text/html', 'application/xhtml+xml'], 384_000],
            'image' => [['image/jpeg', 'image/png', 'image/webp'], 1_500_000],
            'json' => [['application/json'], 16_384],
        };
        $redirects = $kind === 'json' ? 0 : 2;
        for ($hop = 0; $hop <= $redirects && hrtime(true) < $deadline; $hop++) {
            $url = self::url($url);
            if ($url === null) {
                return null;
            }
            $host = strtolower((string)parse_url($url, PHP_URL_HOST));
            $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
            $address = self::resolve($host);
            $milliseconds = min(1500, (int)(($deadline - hrtime(true)) / 1_000_000));
            if ($address === null || $milliseconds < 1) {
                return null;
            }
            $response = self::request($url, $host, $scheme, $address, $milliseconds, $limit, $kind === 'html');
            if ($response === null) {
                return null;
            }
            if ($response['status'] === 200) {
                return in_array($response['mediaType'], $acceptable, true) ? ['url' => $url, 'body' => $response['body']] : null;
            }
            if ($hop === $redirects || !in_array($response['status'], [301, 302, 303, 307, 308], true)) {
                return null;
            }
            $next = self::relative($url, $response['location']);
            if ($next === null || ($scheme === 'https' && !str_starts_with(strtolower($next), 'https://'))) {
                return null;
            }
            $url = $next;
        }
        return null;
    }

    private static function request(
        string $url,
        string $host,
        string $scheme,
        string $address,
        int $milliseconds,
        int $limit,
        bool $allowTruncation
    ): ?array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return null;
        }
        $pinned = str_contains($address, ':') ? "[$address]" : $address;
        $port = $scheme === 'https' ? 443 : 80;
        $body = $location = '';
        $remainingHeaders = 16384;
        $truncated = false;
        $options = [
            CURLOPT_RESOLVE => ["{$host}:{$port}:{$pinned}"],
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_CONNECTTIMEOUT_MS => min(700, $milliseconds),
            CURLOPT_TIMEOUT_MS => $milliseconds,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Causette Link Preview',
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$remainingHeaders, &$location): int {
                $remainingHeaders -= strlen($line);
                if ($remainingHeaders < 0) {
                    return 0;
                }
                if (str_starts_with($line, 'HTTP/')) {
                    $location = '';
                }
                if (strncasecmp($line, 'Location:', 9) === 0) {
                    $location = trim(substr($line, 9));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use (&$body, &$truncated, $limit): int {
                $remaining = $limit - strlen($body);
                if (strlen($data) > $remaining) {
                    $body .= substr($data, 0, $remaining);
                    $truncated = true;
                    return 0;
                }
                $body .= $data;
                return strlen($data);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = strtoupper($scheme);
        } else {
            $options[CURLOPT_PROTOCOLS] = $scheme === 'https' ? CURLPROTO_HTTPS : CURLPROTO_HTTP;
        }
        if (!curl_setopt_array($handle, $options)) {
            return null;
        }
        $complete = curl_exec($handle) !== false;
        if (!$complete && (!$truncated || !$allowTruncation)) {
            return null;
        }
        return [
            'status' => (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            'mediaType' => strtolower(trim(explode(';', (string)curl_getinfo($handle, CURLINFO_CONTENT_TYPE), 2)[0])),
            'body' => $body,
            'location' => $location,
        ];
    }
}
