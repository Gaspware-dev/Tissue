<?php

declare(strict_types=1);

/**
 * Reads posts from other systems into plain arrays: a WordPress export (WXR), Markdown files
 * with front matter, and the JSON the CMS exports. Nothing here touches the site; the plugin
 * saves the items and writes redirects from their old addresses.
 *
 * Each item: title, slug, status (published|draft), published_at (Y-m-d H:i:s or ''), body_html,
 * body_markdown, excerpt, tags, categories, author_name, featured_image, lang, redirect_from.
 */
final class CmsImport
{
    /** @return list<array<string, mixed>> */
    public static function wxr(string $xml): array
    {
        if (!class_exists(SimpleXMLElement::class) || trim($xml) === '') {
            return [];
        }
        $previous = libxml_use_internal_errors(true);
        // No entity loading: an export is data from outside.
        $doc = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($doc === false || !isset($doc->channel)) {
            return [];
        }
        $siteHost = '';
        $base = (string) ($doc->channel->children('wp', true)->base_site_url ?? '');
        if ($base !== '') {
            $siteHost = (string) parse_url($base, PHP_URL_HOST);
        }
        $items = [];
        foreach ($doc->channel->item as $node) {
            $wp = $node->children('wp', true);
            if ((string) $wp->post_type !== 'post') {
                continue;
            }
            $status = (string) $wp->status;
            if (!in_array($status, ['publish', 'draft', 'pending', 'future', 'private'], true)) {
                continue;
            }
            $content = $node->children('content', true);
            $excerpt = $node->children('excerpt', true);
            $creator = $node->children('dc', true);
            $tags = [];
            $categories = [];
            foreach ($node->category as $term) {
                $name = trim((string) $term);
                if ($name === '') {
                    continue;
                }
                if ((string) $term['domain'] === 'post_tag') {
                    $tags[] = $name;
                } elseif ((string) $term['domain'] === 'category' && $name !== 'Uncategorized') {
                    $categories[] = $name;
                }
            }
            $date = trim((string) $wp->post_date);
            $link = trim((string) $node->link);
            $path = (string) parse_url($link, PHP_URL_PATH);
            $host = (string) parse_url($link, PHP_URL_HOST);
            $from = [];
            if ($path !== '' && $path !== '/' && ($siteHost === '' || $host === '' || $host === $siteHost)) {
                $query = (string) parse_url($link, PHP_URL_QUERY);
                $from[] = $query === '' ? $path : $path . '?' . $query;
            }
            $items[] = [
                'title' => trim((string) $node->title),
                'slug' => trim((string) $wp->post_name),
                'status' => $status === 'publish' || $status === 'future' ? 'published' : 'draft',
                'published_at' => $date !== '' && !str_starts_with($date, '0000') ? $date : '',
                'body_html' => self::wordpressBody((string) $content->encoded),
                'body_markdown' => '',
                'excerpt' => trim(strip_tags((string) $excerpt->encoded)),
                'tags' => $tags,
                'categories' => $categories,
                'author_name' => trim((string) $creator->creator),
                'featured_image' => '',
                'lang' => '',
                'redirect_from' => $from,
            ];
        }
        return $items;
    }

    /** WordPress stores paragraphs as blank-line separated text and block comments. */
    private static function wordpressBody(string $html): string
    {
        $html = (string) preg_replace('/<!--\s*\/?wp:.*?-->/s', '', $html);
        $html = (string) preg_replace('/\[caption[^\]]*\](.*?)\[\/caption\]/s', '$1', $html);
        $html = trim($html);
        if ($html !== '' && !preg_match('/<(p|div|h[1-6]|ul|ol|blockquote|pre|figure|table)\b/i', $html)) {
            $paragraphs = preg_split('/\n{2,}/', $html) ?: [];
            $html = implode('', array_map(static fn(string $p): string => '<p>' . nl2br(trim($p)) . '</p>', array_filter($paragraphs, static fn(string $p): bool => trim($p) !== '')));
        }
        return $html;
    }

    /**
     * One Markdown document with optional front matter between --- lines.
     *
     * @return array<string, mixed>|null
     */
    public static function markdown(string $document, string $fallbackTitle = ''): ?array
    {
        $document = str_replace(["\r\n", "\r"], "\n", ltrim($document, "\xEF\xBB\xBF"));
        $meta = [];
        $body = $document;
        if (preg_match('/\A---\n(.*?)\n---\n?(.*)\z/s', $document, $m)) {
            $meta = self::frontMatter($m[1]);
            $body = $m[2];
        }
        $body = trim($body);
        $title = trim((string) ($meta['title'] ?? ''));
        if ($title === '' && preg_match('/^#\s+(.+)$/m', $body, $heading)) {
            $title = trim($heading[1]);
            $body = trim((string) preg_replace('/^#\s+.+\n?/m', '', $body, 1));
        }
        if ($title === '') {
            $title = $fallbackTitle;
        }
        if ($title === '') {
            return null;
        }
        $date = trim((string) ($meta['date'] ?? $meta['published'] ?? ''));
        $stamp = $date === '' ? false : strtotime($date);
        $draft = in_array(strtolower((string) ($meta['draft'] ?? 'false')), ['true', 'yes', '1'], true)
            || strtolower((string) ($meta['status'] ?? '')) === 'draft';
        return [
            'title' => $title,
            'slug' => trim((string) ($meta['slug'] ?? '')),
            'status' => $draft ? 'draft' : 'published',
            'published_at' => $stamp === false ? '' : date('Y-m-d H:i:s', $stamp),
            'body_html' => '',
            'body_markdown' => $body,
            'excerpt' => trim((string) ($meta['excerpt'] ?? $meta['description'] ?? $meta['summary'] ?? '')),
            'tags' => CmsStore::stringList($meta['tags'] ?? []),
            'categories' => CmsStore::stringList($meta['categories'] ?? $meta['category'] ?? []),
            'author_name' => trim((string) ($meta['author'] ?? '')),
            'featured_image' => trim((string) ($meta['image'] ?? $meta['featured_image'] ?? '')),
            'lang' => trim((string) ($meta['lang'] ?? '')),
            'redirect_from' => CmsStore::stringList($meta['redirect_from'] ?? $meta['aliases'] ?? []),
        ];
    }

    /**
     * The small YAML subset blogs use: key: value, key: [a, b] and key: with "- item" lines.
     *
     * @return array<string, mixed>
     */
    public static function frontMatter(string $yaml): array
    {
        $out = [];
        $key = null;
        foreach (explode("\n", $yaml) as $line) {
            if (preg_match('/^\s+-\s*(.*)$/', $line, $m) && $key !== null) {
                $out[$key] = array_merge(is_array($out[$key] ?? null) ? $out[$key] : [], [self::unquote($m[1])]);
                continue;
            }
            if (!preg_match('/^([A-Za-z_][\w-]*):\s*(.*)$/', $line, $m)) {
                continue;
            }
            $key = strtolower($m[1]);
            $value = trim($m[2]);
            if (preg_match('/^\[(.*)\]$/', $value, $list)) {
                $out[$key] = array_values(array_filter(array_map(static fn(string $v): string => self::unquote($v), explode(',', $list[1])), static fn(string $v): bool => $v !== ''));
            } else {
                $out[$key] = $value === '' ? [] : self::unquote($value);
            }
        }
        return $out;
    }

    private static function unquote(string $value): string
    {
        $value = trim($value);
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
            return substr($value, 1, -1);
        }
        return $value;
    }

    /**
     * What the JSON export writes.
     *
     * @return list<array<string, mixed>>
     */
    public static function json(string $json): array
    {
        $data = json_decode($json, true);
        $rows = is_array($data['posts'] ?? null) ? $data['posts'] : (is_array($data) && array_is_list($data) ? $data : []);
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || trim((string) ($row['title'] ?? '')) === '') {
                continue;
            }
            $out[] = [
                'title' => trim((string) $row['title']),
                'slug' => trim((string) ($row['slug'] ?? '')),
                'status' => ($row['status'] ?? '') === 'draft' ? 'draft' : 'published',
                'published_at' => trim((string) ($row['published_at'] ?? '')),
                'body_html' => (string) ($row['body_html'] ?? ''),
                'body_markdown' => (string) ($row['body_markdown'] ?? ''),
                'excerpt' => trim((string) ($row['excerpt'] ?? '')),
                'tags' => CmsStore::stringList($row['tags'] ?? []),
                'categories' => CmsStore::stringList($row['categories'] ?? []),
                'author_name' => trim((string) ($row['author_name'] ?? '')),
                'featured_image' => trim((string) ($row['featured_image'] ?? '')),
                'lang' => trim((string) ($row['lang'] ?? '')),
                'redirect_from' => CmsStore::stringList($row['redirect_from'] ?? []),
            ];
        }
        return $out;
    }
}
