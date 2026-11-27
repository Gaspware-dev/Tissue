<?php

declare(strict_types=1);

/**
 * Static post HTML, RSS, and sitemap. Callers pass already-resolved URLs.
 */
class CmsPublish
{
    /** @param array<string, mixed> $post */
    public static function entryPayload(array $post): array
    {
        $slug = (string) ($post['slug'] ?? '');
        $html = (string) ($post['body_html'] ?? '');
        $image = (string) ($post['featured_image'] ?? '');
        return [
            'id' => (string) ($post['id'] ?? ''),
            'title' => (string) ($post['title'] ?? ''),
            'slug' => $slug,
            'excerpt' => (string) ($post['excerpt'] ?? ''),
            'body' => $html,
            'body_html' => $html,
            'body_markdown' => (string) ($post['body_markdown'] ?? ''),
            'image' => $image,
            'featured_image' => $image,
            'author_name' => (string) ($post['author_name'] ?? ''),
            'author_url' => (string) ($post['author_url'] ?? ''),
            'categories' => is_array($post['categories'] ?? null) ? array_values($post['categories']) : [],
            'tags' => is_array($post['tags'] ?? null) ? array_values($post['tags']) : [],
            'url' => 'posts/' . $slug . '.html',
            'seo_title' => (string) ($post['seo_title'] ?? ''),
            'seo_description' => (string) ($post['seo_description'] ?? ''),
            'og_image' => (string) ($post['og_image'] ?? ''),
            'canonical_url' => (string) ($post['canonical_url'] ?? ''),
            'robots' => (string) ($post['robots'] ?? ''),
            'status' => (string) ($post['status'] ?? ''),
            'published_at' => $post['published_at'] ?? null,
            'updated_at' => $post['updated_at'] ?? null,
        ];
    }

    /** @param array<string, mixed> $post */
    public static function article(array $post): string
    {
        $title = self::esc((string) ($post['title'] ?? ''));
        $author = trim((string) ($post['author_name'] ?? ''));
        $date = trim((string) ($post['published_at'] ?? ''));
        $image = trim((string) ($post['featured_image'] ?? ''));
        $body = (string) ($post['body_html'] ?? '');

        $meta = [];
        if ($author !== '') {
            $meta[] = self::esc($author);
        }
        if ($date !== '') {
            $meta[] = '<time datetime="' . self::esc($date) . '">' . self::esc($date) . '</time>';
        }
        $tax = [];
        foreach (is_array($post['categories'] ?? null) ? $post['categories'] : [] as $cat) {
            $cat = trim((string) $cat);
            if ($cat !== '') {
                $tax[] = self::esc($cat);
            }
        }
        foreach (is_array($post['tags'] ?? null) ? $post['tags'] : [] as $tag) {
            $tag = trim((string) $tag);
            if ($tag !== '') {
                $tax[] = '#' . self::esc($tag);
            }
        }

        $html = '<article class="post-article wrap" itemscope itemtype="https://schema.org/BlogPosting">';
        $html .= '<header class="post-article__header"><h1 itemprop="headline">' . $title . '</h1>';
        if ($meta !== []) {
            $html .= '<p class="post-article__meta">' . implode(' · ', $meta) . '</p>';
        }
        $html .= '</header>';
        if ($image !== '') {
            $html .= '<figure class="post-article__hero"><img src="' . self::esc($image) . '" alt="" itemprop="image"></figure>';
        }
        $html .= '<div class="prose post-article__body" itemprop="articleBody">' . $body . '</div>';
        if ($tax !== []) {
            $html .= '<p class="post-article__tax">' . implode(' · ', $tax) . '</p>';
        }
        $html .= '</article>';
        return $html;
    }

    /**
     * @param list<array<string, mixed>> $posts each item may set href, otherwise url
     */
    public static function indexSection(array $posts): string
    {
        $items = '';
        foreach ($posts as $post) {
            $href = (string) ($post['href'] ?? $post['url'] ?? '');
            $title = self::esc((string) ($post['title'] ?? ''));
            $excerpt = trim((string) ($post['excerpt'] ?? ''));
            $date = trim((string) ($post['published_at'] ?? ''));
            $items .= '<article class="post-list__item"><h2><a href="' . self::esc($href) . '">' . $title . '</a></h2>';
            if ($date !== '') {
                $items .= '<p><time datetime="' . self::esc($date) . '">' . self::esc($date) . '</time></p>';
            }
            if ($excerpt !== '') {
                $items .= '<p>' . self::esc($excerpt) . '</p>';
            }
            $items .= '</article>';
        }
        return '<section class="post-list wrap"><h1>Posts</h1><div class="post-list__items">' . $items . '</div></section>';
    }

    /**
     * @param array<string, mixed> $post
     */
    public static function postJsonLd(array $post, string $canonical, string $image, string $siteTitle): string
    {
        $description = trim((string) ($post['seo_description'] ?? ''));
        if ($description === '') {
            $description = trim((string) ($post['excerpt'] ?? ''));
        }
        $author = trim((string) ($post['author_name'] ?? ''));
        if ($author === '') {
            $author = $siteTitle;
        }
        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'BlogPosting',
            'headline' => (string) ($post['title'] ?? ''),
            'description' => $description,
            'datePublished' => $post['published_at'] ?? $post['created_at'] ?? null,
            'dateModified' => $post['updated_at'] ?? $post['published_at'] ?? null,
            'mainEntityOfPage' => [
                '@type' => 'WebPage',
                '@id' => $canonical,
            ],
            'author' => [
                '@type' => 'Person',
                'name' => $author,
            ],
        ];
        $authorUrl = trim((string) ($post['author_url'] ?? ''));
        if ($authorUrl !== '') {
            $data['author']['url'] = $authorUrl;
        }
        if ($image !== '') {
            $data['image'] = [$image];
        }
        $tags = is_array($post['tags'] ?? null) ? $post['tags'] : [];
        if ($tags !== []) {
            $data['keywords'] = implode(', ', array_map('strval', $tags));
        }
        return self::json($data);
    }

    public static function collectionJsonLd(string $name, string $url): string
    {
        return self::json([
            '@context' => 'https://schema.org',
            '@type' => 'CollectionPage',
            'name' => $name,
            'url' => $url,
        ]);
    }

    /**
     * @param array{title: string, link: string, self: string} $channel
     * @param list<array{title?: string, link?: string, description?: string, published_at?: string|null}> $posts
     */
    public static function feedXml(array $channel, array $posts): string
    {
        $title = self::esc((string) $channel['title']);
        $link = self::esc((string) $channel['link']);
        $self = self::esc((string) $channel['self']);
        $items = '';
        foreach ($posts as $post) {
            $when = (string) ($post['published_at'] ?? '');
            $stamp = strtotime($when);
            if ($stamp === false) {
                $stamp = time();
            }
            $pub = self::esc(date('D, d M Y H:i:s O', $stamp));
            $itemLink = self::esc((string) ($post['link'] ?? ''));
            $items .= "<item>\n<title>" . self::esc((string) ($post['title'] ?? '')) . "</title>\n"
                . "<link>{$itemLink}</link>\n<guid>{$itemLink}</guid>\n"
                . "<pubDate>{$pub}</pubDate>\n"
                . '<description>' . self::esc((string) ($post['description'] ?? '')) . "</description>\n</item>\n";
        }
        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<rss version=\"2.0\">\n<channel>\n<title>{$title}</title>\n<link>{$link}</link>\n"
            . "<description>Posts from {$title}</description>\n"
            . "<atom:link xmlns:atom=\"http://www.w3.org/2005/Atom\" href=\"{$self}\" rel=\"self\" type=\"application/rss+xml\"/>\n"
            . $items
            . "</channel>\n</rss>\n";
    }

    /**
     * @param list<array{loc: string, lastmod: string}> $urls
     */
    public static function sitemapXml(array $urls): string
    {
        $body = '';
        foreach ($urls as $url) {
            $loc = self::esc((string) $url['loc']);
            $last = self::esc(substr((string) $url['lastmod'], 0, 10));
            $body .= "<url><loc>{$loc}</loc><lastmod>{$last}</lastmod></url>\n";
        }
        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n"
            . $body
            . "</urlset>\n";
    }

    /** @param array<string, mixed> $data */
    private static function json(array $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return '{}';
        }
        return str_replace('<', '\u003c', $json);
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
