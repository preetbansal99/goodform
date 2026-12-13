<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

final class UtmTagger
{
    /**
     * Append or merge clean UTM parameters onto every HTTP/HTTPS URL inside a post body.
     */
    public static function tagContent(
        string $content,
        string $platform,
        string $campaign,
        ?string $contentTag = null,
        string $medium = 'social',
    ): string {
        return (string) preg_replace_callback(
            '#https?://[^\s\)\]]+#i',
            static fn (array $matches): string => self::tagUrl($matches[0], $platform, $campaign, $contentTag, $medium),
            $content,
        );
    }

    public static function tagUrl(
        string $url,
        string $platform,
        string $campaign,
        ?string $contentTag = null,
        string $medium = 'social',
    ): string {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return $url;
        }

        $query = [];
        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }

        $query['utm_source'] ??= Str::slug($platform, '_');
        $query['utm_medium'] ??= Str::slug($medium, '_');
        $query['utm_campaign'] ??= Str::slug($campaign, '_');
        if ($contentTag !== null && trim($contentTag) !== '') {
            $query['utm_content'] ??= Str::slug($contentTag, '_');
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = $parts['path'] ?? '';
        $fragment = isset($parts['fragment']) ? '#'.$parts['fragment'] : '';

        return sprintf(
            '%s://%s%s%s?%s%s',
            $parts['scheme'],
            $parts['host'],
            $port,
            $path,
            http_build_query($query),
            $fragment,
        );
    }
}
