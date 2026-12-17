<?php

declare(strict_types=1);

namespace Causette\Messaging;

use Closure;
use DOMDocument;
use DOMElement;

require_once __DIR__ . '/PreviewHttp.php';

final class LinkPreview
{
    public static function target(string $content): ?string
    {
        preg_match_all('~(?<![\pL\pN/])https?://[^\s<>"\x27]+~iu', $content, $matches);
        foreach ($matches[0] ?? [] as $candidate) {
            if (strlen($candidate) > 2064) {
                continue;
            }
            $candidate = rtrim($candidate, '.,!?;:');
            foreach ([')' => '(', ']' => '[', '}' => '{'] as $closing => $opening) {
                while (str_ends_with($candidate, $closing) && substr_count($candidate, $closing) > substr_count($candidate, $opening)) {
                    $candidate = rtrim(substr($candidate, 0, -1), '.,!?;:');
                }
            }
            $url = PreviewHttp::url($candidate);
            if ($url !== null) {
                return $url;
            }
        }
        return null;
    }

    public static function generate(string $url, ?Closure $fetch = null): ?array
    {
        $deadline = hrtime(true) + 2_500_000_000;
        $fetch ??= static fn(string $target, string $kind): ?array => PreviewHttp::fetch($target, $kind, $deadline);
        $youtube = self::youtubeId($url);
        if ($youtube !== null) {
            [$title, $imageUrl] = self::youtubeMetadata($youtube, $fetch);
            $description = '';
        } else {
            $page = $fetch($url, 'html');
            [$title, $description, $imageUrl] = $page === null ? ['', '', null] : self::metadata($page['body'], $page['url']);
        }
        $image = null;
        if ($imageUrl !== null && function_exists('imagecreatefromstring')) {
            $response = $fetch($imageUrl, 'image');
            $image = $response === null ? null : self::thumbnail($response['body']);
        }
        if ($title === '' && $description === '' && $image === null && $youtube === null) {
            return null;
        }
        return [
            'url' => $url,
            'title' => $title === '' && $youtube === null ? (string)parse_url($url, PHP_URL_HOST) : $title,
            'description' => $description,
            'image' => $image,
            'youtube' => $youtube,
        ];
    }

    private static function youtubeMetadata(string $id, Closure $fetch): array
    {
        $watch = 'https://www.youtube.com/watch?v=' . $id;
        $response = $fetch('https://www.youtube.com/oembed?url=' . rawurlencode($watch) . '&format=json', 'json');
        $metadata = json_decode($response['body'] ?? '', true, 16);
        $title = is_string($metadata['title'] ?? null) ? self::text($metadata['title'], 160) : '';
        $thumbnail = is_string($metadata['thumbnail_url'] ?? null) ? PreviewHttp::url($metadata['thumbnail_url']) : null;
        return [$title, $thumbnail !== null && str_starts_with($thumbnail, 'https://i.ytimg.com/') ? $thumbnail : null];
    }

    private static function metadata(string $html, string $url): array
    {
        if (!class_exists(DOMDocument::class) || trim($html) === '') {
            return ['', '', null];
        }
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $head = $document->getElementsByTagName('head')->item(0);
        if (!$head instanceof DOMElement) {
            return ['', '', null];
        }
        $fields = [];
        $keys = ['og:title', 'og:description', 'og:image', 'og:image:secure_url', 'twitter:title',
            'twitter:description', 'twitter:image', 'description'];
        foreach ($head->getElementsByTagName('meta') as $meta) {
            $key = strtolower(trim($meta->getAttribute('property') ?: $meta->getAttribute('name')));
            $value = trim($meta->getAttribute('content'));
            if (in_array($key, $keys, true) && $value !== '') {
                $fields[$key] ??= $value;
            }
        }
        $title = $fields['og:title'] ?? $fields['twitter:title'] ?? $head->getElementsByTagName('title')->item(0)?->textContent ?? '';
        $description = $fields['og:description'] ?? $fields['twitter:description'] ?? $fields['description'] ?? '';
        $image = $fields['og:image:secure_url'] ?? $fields['og:image'] ?? $fields['twitter:image'] ?? '';
        $imageUrl = PreviewHttp::relative($url, $image);
        if ($imageUrl !== null && str_starts_with($url, 'https://') && !str_starts_with($imageUrl, 'https://')) {
            $imageUrl = null;
        }
        return [self::text($title, 160), self::text($description, 280), $imageUrl];
    }

    private static function text(string $value, int $length): string
    {
        $value = trim(preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $value) ?? '');
        preg_match('/\A.{0,' . $length . '}/us', $value, $match);
        return $match[0] ?? '';
    }

    private static function thumbnail(string $bytes): ?string
    {
        $info = @getimagesizefromstring($bytes);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || $info[0] < 1 || $info[1] < 1 || $info[0] > 3000 || $info[1] > 3000 || $info[0] * $info[1] > 4_000_000
        ) {
            return null;
        }
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            return null;
        }
        $scale = min(1, 320 / $info[0], 200 / $info[1]);
        $width = max(1, (int)($info[0] * $scale));
        $height = max(1, (int)($info[1] * $scale));
        $canvas = imagecreatetruecolor($width, $height);
        if ($canvas === false) {
            return null;
        }
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 245, 245, 245));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);
        ob_start();
        try {
            $encoded = imagejpeg($canvas, null, 55) ? ob_get_contents() : false;
        } finally {
            ob_end_clean();
        }
        return is_string($encoded) && $encoded !== '' && strlen($encoded) <= 12_000 ? base64_encode($encoded) : null;
    }

    private static function youtubeId(string $url): ?string
    {
        $parts = parse_url($url);
        $path = $parts['path'] ?? '';
        $id = null;
        $host = $parts['host'] ?? '';
        if ($host === 'youtu.be') {
            $id = substr($path, 1);
        } elseif (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com'], true)) {
            if ($path === '/watch' && preg_match('/(?:^|&)v=([^&]+)/', $parts['query'] ?? '', $match)) {
                $id = $match[1];
            } elseif (preg_match('~\A/(?:shorts|live|embed)/([^/]+)\z~', $path, $match)) {
                $id = $match[1];
            }
        }
        return is_string($id) && preg_match('/\A[A-Za-z0-9_-]{11}\z/', $id) ? $id : null;
    }
}
