<?php

declare(strict_types=1);

/**
 * Reads HTML files someone put in posts/ by hand, so posts.html, posts/index.json, the
 * sitemap, and the feed can list them next to CMS posts. Pure functions; the plugin does the
 * file system access.
 */
class CmsScan
{
    /** Files larger than this are skipped. */
    public const MAX_BYTES = 2_000_000;

    /**
     * True when a file name in posts/ may be a hand-made post: an .html file that is not the
     * old index redirect and not a file the CMS wrote.
     *
     * @param list<string> $excluded base names without .html
     */
    public static function isCandidate(string $basename, array $excluded): bool
    {
        if (!preg_match('/^[^.\/\\\\][^\/\\\\]*\.html$/i', $basename)) {
            return false;
        }
        $name = substr($basename, 0, -5);
        if ($name === '' || strtolower($name) === 'index') {
            return false;
        }
        return !in_array($name, $excluded, true);
    }

    /**
     * True for HTML the CMS published from its Post template, recognised by the article
     * markup. Covers files written before the CMS kept a list of what it wrote.
     */
    public static function looksLikeCmsOutput(string $html): bool
    {
        return str_contains($html, 'post-article') && str_contains($html, 'schema.org/BlogPosting');
    }

    /**
     * Listing fields for one hand-made post, shaped like a CMS post so the same code can
     * render it. Null when the page asks not to be indexed.
     *
     * @param callable(string): string $siteUrl turns a site-relative path into a public URL
     * @return array<string, mixed>|null
     */
    public static function parse(string $html, string $basename, int $mtime, callable $siteUrl): ?array
    {
        $name = substr($basename, 0, -5);
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($doc);

        $metas = [];
        foreach ($xpath->query('//meta[@content]') ?: [] as $meta) {
            if (!$meta instanceof DOMElement) {
                continue;
            }
            $key = strtolower(trim($meta->getAttribute('property') ?: $meta->getAttribute('name')));
            if ($key !== '') {
                $metas[$key][] = trim($meta->getAttribute('content'));
            }
        }
        $meta = static fn (string $key): string => (string) ($metas[$key][0] ?? '');

        if (str_contains(strtolower($meta('robots')), 'noindex')) {
            return null;
        }

        $text = static function (string $query) use ($xpath): string {
            $node = ($xpath->query($query) ?: null)?->item(0);
            return $node ? trim((string) preg_replace('/\s+/u', ' ', $node->textContent)) : '';
        };
        $attr = static function (string $query, string $name) use ($xpath): string {
            $node = ($xpath->query($query) ?: null)?->item(0);
            return $node instanceof DOMElement ? trim($node->getAttribute($name)) : '';
        };

        $title = $meta('og:title') ?: $text('//title') ?: $text('//h1');
        if ($title === '') {
            $title = ucfirst(trim((string) preg_replace('/[-_]+/', ' ', (string) preg_replace('/-\d{4}-\d{2}-\d{2}(-\d{4})?$/', '', $name))));
        }

        $excerpt = $meta('description') ?: $meta('og:description');
        if ($excerpt === '') {
            $excerpt = $text('(//article//p | //main//p | //p)[1]');
        }
        if (mb_strlen($excerpt) > 220) {
            $excerpt = rtrim(mb_substr($excerpt, 0, 219)) . '…';
        }

        $image = $meta('og:image') ?: $attr('(//article//img | //main//img | //img)[1]', 'src');
        $image = $image === '' ? '' : self::resolveUrl($image, $siteUrl);

        $published = self::dateTime($meta('article:published_time'))
            ?? self::dateTime($attr('(//time[@datetime])[1]', 'datetime'))
            ?? self::dateTime($meta('date'))
            ?? self::fileNameDate($name)
            ?? date('Y-m-d H:i:s', $mtime);
        $updated = self::dateTime($meta('article:modified_time')) ?? date('Y-m-d H:i:s', $mtime);

        $tags = $metas['article:tag'] ?? [];
        if ($tags === [] && $meta('keywords') !== '') {
            $tags = preg_split('/\s*,\s*/', $meta('keywords')) ?: [];
        }

        return [
            'id' => 0,
            'source' => 'file',
            'title' => $title,
            'slug' => $name,
            'file' => $name,
            'excerpt' => $excerpt,
            'featured_image' => $image,
            'author_name' => $meta('author') ?: $meta('article:author'),
            'categories' => self::labels($metas['article:section'] ?? []),
            'tags' => self::labels($tags),
            'body_text' => mb_substr($text('(//article | //main | //body)[1]'), 0, 20000),
            'status' => 'published',
            'published_at' => $published,
            'updated_at' => $updated,
        ];
    }

    /**
     * An image URL from a file in posts/, made usable from any page: relative paths are
     * resolved against posts/ and turned into public URLs.
     *
     * @param callable(string): string $siteUrl
     */
    public static function resolveUrl(string $url, callable $siteUrl): string
    {
        if (preg_match('#^(data:|[a-z][a-z0-9+.-]*:|//|/|\#)#i', $url)) {
            return $url;
        }
        $parts = [];
        foreach (explode('/', 'posts/' . $url) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        return $siteUrl(implode('/', $parts));
    }

    private static function dateTime(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $stamp = strtotime($value);
        return $stamp === false ? null : date('Y-m-d H:i:s', $stamp);
    }

    /** title-YYYY-MM-DD-HHMM or name-YYYY-MM-DD, the CMS file name pattern. */
    private static function fileNameDate(string $name): ?string
    {
        if (!preg_match('/(\d{4})-(\d{2})-(\d{2})(?:-(\d{2})(\d{2}))?$/', $name, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        $time = isset($m[4]) && $m[4] !== '' ? $m[4] . ':' . $m[5] . ':00' : '00:00:00';
        return "{$m[1]}-{$m[2]}-{$m[3]} {$time}";
    }

    /**
     * @param list<mixed> $values
     * @return list<string>
     */
    private static function labels(array $values): array
    {
        $out = [];
        foreach ($values as $value) {
            $value = trim((string) $value);
            if ($value !== '' && !in_array($value, $out, true)) {
                $out[] = $value;
            }
        }
        return $out;
    }
}
