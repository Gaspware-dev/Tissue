<?php

declare(strict_types=1);

/**
 * Static post HTML, RSS, and sitemap. Callers pass already-resolved URLs.
 */
class CmsPublish
{
    /** Site-relative path of the listing page. */
    public const INDEX_PATH = 'posts.html';

    /** Site-relative path of the post list that posts.html loads. */
    public const JSON_PATH = 'posts/index.json';

    /** Slug prefix of everything the CMS publishes besides posts.html. */
    public const POSTS_PREFIX = 'posts/';

    /**
     * Menu destinations Sneeze's navDestination() should offer: the blog index. Tag, category
     * and author lists are query strings on it, and the slug is the same in every language,
     * so there is one entry and no per-language ones.
     *
     * @return list<array{id: string, label: string, url: string, auto: bool}>
     */
    public static function navDestinations(): array
    {
        return [['id' => 'blog', 'label' => 'Blog', 'url' => self::INDEX_PATH, 'auto' => false]];
    }

    /**
     * File name (without .html) of a post under posts/. Posts published before file names
     * were stored keep their slug, so old links still work.
     *
     * @param array<string, mixed> $post
     */
    public static function postFile(array $post): string
    {
        $file = trim((string) ($post['file'] ?? ''));
        return $file !== '' ? $file : (string) ($post['slug'] ?? '');
    }

    /** @param array<string, mixed> $post */
    public static function postPath(array $post): string
    {
        // Sneeze pages listed on posts.html keep their own address.
        $path = trim((string) ($post['path'] ?? ''));
        if ($path !== '') {
            return $path;
        }
        return 'posts/' . self::postFile($post) . '.html';
    }

    /** Fields whose before and after values the activity log shows for an edited post. */
    private const AUDITED_FIELDS = ['title', 'slug', 'status', 'published_at', 'excerpt', 'featured_image', 'author_name', 'categories', 'tags', 'series', 'pinned', 'seo_title', 'seo_description', 'robots'];

    /**
     * details.changes for audit(): field => [before, after] for the fields that changed, cut to
     * 120 characters, and the body as its reading time before and after, so the entry stays small.
     *
     * @param array<string, mixed>|null $before
     * @param array<string, mixed> $after
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public static function auditChanges(?array $before, array $after): array
    {
        $flat = static function (mixed $v): string {
            $text = is_array($v) ? implode(', ', array_map('strval', $v)) : (is_bool($v) ? ($v ? 'yes' : 'no') : trim((string) $v));
            return mb_strlen($text) > 120 ? mb_substr($text, 0, 117) . '…' : $text;
        };
        $out = [];
        foreach (self::AUDITED_FIELDS as $field) {
            $old = $before === null ? '' : $flat($before[$field] ?? '');
            $new = $flat($after[$field] ?? '');
            if ($old !== $new) {
                $out[$field] = [$old, $new];
            }
        }
        if ($before !== null && (string) ($before['body_html'] ?? '') !== (string) ($after['body_html'] ?? '')) {
            $out['body'] = [self::readingMinutes($before) . ' min', self::readingMinutes($after) . ' min'];
        }
        return $out;
    }

    /**
     * File name for a newly published post: title-YYYY-MM-DD-HHMM. A number is appended
     * when another post already uses the name.
     *
     * @param list<string> $taken
     */
    public static function newPostFile(string $title, string $publishedAt, array $taken): string
    {
        $stamp = strtotime($publishedAt);
        if ($stamp === false) {
            $stamp = time();
        }
        $base = CmsStore::slugify('', $title) . '-' . date('Y-m-d-Hi', $stamp);
        $file = $base;
        $n = 2;
        while (in_array($file, $taken, true)) {
            $file = $base . '-' . $n;
            $n++;
        }
        return $file;
    }

    /**
     * posts/index.json, which posts.html loads to list posts.
     *
     * @param list<array<string, mixed>> $items
     */
    public static function postsJson(array $items, string $generatedAt): string
    {
        $json = json_encode(
            ['generated_at' => $generatedAt, 'posts' => array_values($items)],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );
        return ($json === false ? '{"posts":[]}' : $json) . "\n";
    }

    /** Static stand-in for the old posts/index.html that sends visitors to posts.html. */
    public static function redirectHtml(string $target): string
    {
        $href = self::esc($target);
        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="robots" content="noindex,follow">
  <meta http-equiv="refresh" content="0; url={$href}">
  <link rel="canonical" href="{$href}">
  <title>Posts</title>
</head>
<body>
  <p><a href="{$href}">Posts</a></p>
</body>
</html>

HTML;
    }

    /**
     * Read back image URLs from a compiled document of <img data-cms-i="N" src="..."> tags.
     *
     * @return array<int, string>
     */
    public static function resolvedImages(string $html): array
    {
        $out = [];
        if (!preg_match_all('/<img\b[^>]*>/i', $html, $tags)) {
            return $out;
        }
        foreach ($tags[0] as $tag) {
            if (!preg_match('/\bdata-cms-i\s*=\s*["\']?(\d+)/i', $tag, $i)) {
                continue;
            }
            if (preg_match('/\bsrc\s*=\s*"([^"]*)"/i', $tag, $src)
                || preg_match("/\\bsrc\\s*=\\s*'([^']*)'/i", $tag, $src)
                || preg_match('/\bsrc\s*=\s*([^\s>]+)/i', $tag, $src)) {
                $out[(int) $i[1]] = html_entity_decode($src[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        return $out;
    }

    /**
     * What Sneeze's media pipeline added around each <img data-cms-i="N">: the inline style
     * (object-position from the image's focal point), srcset and sizes, and the <source>s of a
     * <picture> (WebP, and the small and medium crops set in the media library). URLs are as
     * compiled, relative to the site root; $url makes them public.
     *
     * @param callable(string): string $url
     * @return array<int, array{style: string, srcset: string, sizes: string, sources: list<array{media: string, type: string, srcset: string}>}>
     */
    public static function resolvedImageDetails(string $html, callable $url): array
    {
        $attr = static function (string $tag, string $name): string {
            if (preg_match('/\s' . $name . '\s*=\s*"([^"]*)"/i', $tag, $m) || preg_match("/\\s" . $name . "\\s*=\\s*'([^']*)'/i", $tag, $m)) {
                return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            return '';
        };
        $srcset = static function (string $value) use ($url): string {
            $parts = [];
            foreach (array_filter(array_map('trim', explode(',', $value))) as $candidate) {
                $bits = preg_split('/\s+/', $candidate, 2) ?: [];
                $parts[] = $url((string) $bits[0]) . (isset($bits[1]) ? ' ' . $bits[1] : '');
            }
            return implode(', ', $parts);
        };
        $out = [];
        if (!preg_match_all('#(?:<picture\b[^>]*>((?:(?!</picture>|<img\b).)*))?(<img\b[^>]*>)#is', $html, $found, PREG_SET_ORDER)) {
            return $out;
        }
        foreach ($found as $match) {
            $tag = $match[2];
            if (!preg_match('/\bdata-cms-i\s*=\s*["\']?(\d+)/i', $tag, $i)) {
                continue;
            }
            $sources = [];
            if (($match[1] ?? '') !== '' && preg_match_all('/<source\b[^>]*>/i', $match[1], $tags)) {
                foreach ($tags[0] as $source) {
                    $sources[] = ['media' => $attr($source, 'media'), 'type' => $attr($source, 'type'), 'srcset' => $srcset($attr($source, 'srcset'))];
                }
            }
            $own = $attr($tag, 'srcset');
            $out[(int) $i[1]] = [
                'style' => $attr($tag, 'style'),
                'srcset' => $own === '' ? '' : $srcset($own),
                'sizes' => $attr($tag, 'sizes'),
                'sources' => $sources,
            ];
        }
        return $out;
    }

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
            'url' => self::postPath($post),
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
     * Plain text for the Post template. body is raw HTML for {{{post.body}}}. date and
     * reading_time follow the layout options; datetime is for <time datetime>.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $options layout options from CmsDesign::clean()
     * @param callable(string, string): string|null $termHref link for a tag or category
     * @return array<string, mixed>
     */
    public static function templatePost(array $post, string $href, array $options = [], ?callable $termHref = null): array
    {
        $options = $options === [] ? CmsDesign::defaults() : $options;
        $tags = self::labels($post['tags'] ?? []);
        $categories = self::labels($post['categories'] ?? []);
        $links = static function (string $kind, array $names) use ($termHref): array {
            $out = [];
            foreach ($names as $name) {
                $out[] = ['name' => $name, 'href' => $termHref ? $termHref($kind, $name) : ''];
            }
            return $out;
        };
        $published = trim((string) ($post['published_at'] ?? ''));
        return [
            'title' => trim((string) ($post['title'] ?? '')),
            'excerpt' => trim((string) ($post['excerpt'] ?? '')),
            'body' => (string) ($post['body_html'] ?? ''),
            'image' => trim((string) ($post['featured_image'] ?? '')),
            'author' => implode(', ', self::authorsOf($post)),
            'author_url' => trim((string) ($post['author_url'] ?? '')),
            'categories' => $categories,
            'tags' => $tags,
            'category_links' => $links('category', $categories),
            'tag_links' => $links('tag', $tags),
            'has_terms' => $tags !== [] || $categories !== [],
            'authors' => self::authorsOf($post),
            'lang' => (string) ($post['lang'] ?? ''),
            'translations' => is_array($post['translations'] ?? null) ? $post['translations'] : [],
            'has_translations' => !empty($post['translations']),
            'author_links' => $links('author', self::authorsOf($post)),
            'has_coauthors' => count(self::authorsOf($post)) > 1,
            'published_at' => $published,
            'date' => CmsDesign::formatDate($published, (string) $options['date_format'], (bool) $options['date_show_time']),
            'datetime' => self::isoDate($published),
            'reading_time' => CmsDesign::readingTime(self::readingMinutes($post), (string) $options['reading_time_label']),
            'href' => $href,
            'type' => self::postType($post),
            'is_link' => self::postType($post) === 'link',
            'is_note' => self::postType($post) === 'note',
            'link' => trim((string) ($post['link_url'] ?? '')),
        ];
    }

    /**
     * One row for {{#each posts}} on the Posts template and for posts/index.json.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $options layout options from CmsDesign::clean()
     * @return array<string, mixed>
     */
    public static function indexItem(array $post, string $href, array $options = []): array
    {
        $options = $options === [] ? CmsDesign::defaults() : $options;
        $published = trim((string) ($post['published_at'] ?? ''));
        return [
            'title' => trim((string) ($post['title'] ?? '')),
            'href' => $href,
            'excerpt' => trim((string) ($post['excerpt'] ?? '')),
            'published_at' => $published,
            'date' => CmsDesign::formatDate($published, (string) $options['date_format'], (bool) $options['date_show_time']),
            'datetime' => self::isoDate($published),
            'reading_time' => CmsDesign::readingTime(self::readingMinutes($post), (string) $options['reading_time_label']),
            'image' => trim((string) ($post['featured_image'] ?? '')),
            'author' => trim((string) ($post['author_name'] ?? '')),
            'categories' => self::labels($post['categories'] ?? []),
            'tags' => self::labels($post['tags'] ?? []),
            'pinned' => !empty($post['pinned']),
            'type' => self::postType($post),
            'link' => trim((string) ($post['link_url'] ?? '')),
        ];
    }

    /** article, link (a short comment on an address) or note (no title shown by themes that care). */
    public static function postType(array $post): string
    {
        $type = (string) ($post['post_type'] ?? '');
        return in_array($type, ['link', 'note'], true) ? $type : 'article';
    }

    /**
     * Pinned posts first, each group keeping its order (newest first). Used for posts.html,
     * posts/index.json, the tag and category pages, and the Latest posts block.
     *
     * @param list<array<string, mixed>> $posts
     * @return list<array<string, mixed>>
     */
    public static function pinnedFirst(array $posts): array
    {
        $pinned = [];
        $rest = [];
        foreach ($posts as $post) {
            if (!empty($post['pinned'])) {
                $pinned[] = $post;
            } else {
                $rest[] = $post;
            }
        }
        return array_merge($pinned, $rest);
    }

    /** The key two series names share when they differ only in case and punctuation. */
    public static function seriesKey(string $name): string
    {
        return self::termSlug($name);
    }

    /**
     * The series $post belongs to: every listed CMS post with the same series name, oldest
     * first, so part 1 is the first one published. A post that is not listed yet (a preview)
     * is placed by its date. Null when the post is in no series.
     *
     * @param list<array<string, mixed>> $listed
     * @param array<string, mixed> $post
     * @return array{name: string, part: int, total: int, parts: list<array<string, mixed>>, previous: array<string, mixed>|null, next: array<string, mixed>|null}|null
     */
    public static function series(array $listed, array $post): ?array
    {
        $name = trim((string) ($post['series'] ?? ''));
        if ($name === '' || self::seriesKey($name) === '') {
            return null;
        }
        $key = self::seriesKey($name);
        $file = self::postFile($post);
        $parts = [];
        $seen = false;
        foreach ($listed as $row) {
            // Hand-made files and listed pages have no series.
            if (isset($row['source']) || self::seriesKey((string) ($row['series'] ?? '')) !== $key) {
                continue;
            }
            if ($file !== '' && self::postFile($row) === $file) {
                $row = $post;
                $row['__current'] = true;
                $seen = true;
            }
            $parts[] = $row;
        }
        if (!$seen) {
            $parts[] = $post + ['__current' => true];
        }
        usort($parts, static function (array $a, array $b): int {
            return [(string) ($a['published_at'] ?? ''), (int) ($a['id'] ?? 0)] <=> [(string) ($b['published_at'] ?? ''), (int) ($b['id'] ?? 0)];
        });
        $index = 0;
        foreach ($parts as $i => $row) {
            if (!empty($row['__current'])) {
                $index = $i;
            }
            unset($parts[$i]['__current']);
        }
        return [
            'name' => $name,
            'part' => $index + 1,
            'total' => count($parts),
            'parts' => $parts,
            'previous' => $parts[$index - 1] ?? null,
            'next' => $parts[$index + 1] ?? null,
        ];
    }

    /** Words in a post's body, read at about 220 words a minute, at least one minute. */
    public static function readingMinutes(array $post): int
    {
        $text = self::plainText($post);
        $words = $text === '' ? 0 : count(preg_split('/\s+/u', $text) ?: []);
        return max(1, (int) round($words / 220));
    }

    /** The body of a post as plain text, for search and reading time. */
    public static function plainText(array $post): string
    {
        $text = isset($post['body_text']) ? (string) $post['body_text'] : html_entity_decode(
            strip_tags((string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', str_replace('<', ' <', (string) ($post['body_html'] ?? '')))),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** Excerpt made from a body when none is written: plain text cut at a word within 160 characters. Mirrored by autoExcerpt() in cms-app.js. */
    public static function autoExcerpt(string $html): string
    {
        $text = self::plainText(['body_html' => $html]);
        if (mb_strlen($text) <= 160) {
            return $text;
        }
        $cut = mb_substr($text, 0, 160);
        $space = mb_strrpos($cut, ' ');
        return rtrim($space !== false && $space > 80 ? mb_substr($cut, 0, $space) : $cut, " ,.;:!?-") . '…';
    }

    /** Source of the first image in a body, or '' (data: URLs are skipped). */
    public static function firstImage(string $html): string
    {
        if (preg_match_all('/<img\b[^>]*?\ssrc\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $src = html_entity_decode(trim((string) ($hit[1] !== '' ? $hit[1] : ($hit[2] ?? ''))), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ($src !== '' && !str_starts_with(strtolower($src), 'data:')) {
                    return $src;
                }
            }
        }
        return '';
    }

    /** A stored date as ISO 8601 for <time datetime>, or '' when it cannot be read. */
    public static function isoDate(string $value): string
    {
        $stamp = self::timestamp($value);
        return $stamp === null ? '' : date('c', $stamp);
    }

    public static function timestamp(mixed $value): ?int
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $stamp = strtotime($value);
        return $stamp === false ? null : $stamp;
    }

    /** True when a published post's date is still in the future, so it is not live yet. */
    public static function isScheduled(array $post, ?int $now = null): bool
    {
        $stamp = self::timestamp($post['published_at'] ?? null);
        return $stamp !== null && $stamp > ($now ?? time());
    }

    /**
     * The post just before and after $post in a newest-first list. A post that is not in the
     * list yet (a preview) is placed by its date.
     *
     * @param list<array<string, mixed>> $listed
     * @param array<string, mixed> $post
     * @return array{older: array<string, mixed>|null, newer: array<string, mixed>|null}
     */
    public static function neighbours(array $listed, array $post): array
    {
        $listed = array_values($listed);
        $file = self::postFile($post);
        foreach ($listed as $i => $row) {
            if (self::postFile($row) === $file) {
                return ['older' => $listed[$i + 1] ?? null, 'newer' => $listed[$i - 1] ?? null];
            }
        }
        $at = (string) ($post['published_at'] ?? '');
        $older = null;
        $newer = null;
        foreach ($listed as $row) {
            if ((string) ($row['published_at'] ?? '') > $at) {
                $newer = $row;
            } elseif ($older === null) {
                $older = $row;
            }
        }
        return ['older' => $older, 'newer' => $newer];
    }

    /**
     * Up to $limit other posts: those sharing the most tags and categories first, then the
     * newest, so a post with no matches still suggests something to read.
     *
     * @param list<array<string, mixed>> $listed newest first
     * @param array<string, mixed> $post
     * @return list<array<string, mixed>>
     */
    public static function related(array $listed, array $post, int $limit): array
    {
        $file = self::postFile($post);
        $slugs = static function (array $row, string $field): array {
            return array_map([self::class, 'termSlug'], self::labels($row[$field] ?? []));
        };
        $tags = $slugs($post, 'tags');
        $categories = $slugs($post, 'categories');
        $scored = [];
        $rest = [];
        foreach (array_values($listed) as $i => $row) {
            if (self::postFile($row) === $file) {
                continue;
            }
            $score = 2 * count(array_intersect($tags, $slugs($row, 'tags')))
                + count(array_intersect($categories, $slugs($row, 'categories')));
            if ($score > 0) {
                $scored[] = ['score' => $score, 'i' => $i, 'row' => $row];
            } else {
                $rest[] = $row;
            }
        }
        usort($scored, static fn (array $a, array $b): int => [$b['score'], $a['i']] <=> [$a['score'], $b['i']]);
        $out = array_column($scored, 'row');
        foreach ($rest as $row) {
            $out[] = $row;
        }
        return array_slice($out, 0, max(0, $limit));
    }

    /** Tag, category and author kinds, each with its own folder under posts/. */
    public const TERM_KINDS = ['tag', 'category', 'author'];

    /** The kinds that get pages: authors only when the option is on. */
    public static function termKinds(array $options): array
    {
        return empty($options['author_pages']) ? ['tag', 'category'] : self::TERM_KINDS;
    }

    /** The post field a term kind reads. */
    public static function termField(string $kind): string
    {
        return ['tag' => 'tags', 'category' => 'categories', 'author' => 'authors'][$kind] ?? 'tags';
    }

    /**
     * Author and co-authors, once each.
     *
     * @return list<string>
     */
    public static function authorsOf(array $post): array
    {
        return self::labels(array_merge([(string) ($post['author_name'] ?? '')], CmsStore::stringList($post['coauthors'] ?? [])));
    }

    /**
     * Tag or category names used by the posts, in first-seen spelling, one per URL.
     *
     * @param list<array<string, mixed>> $posts
     * @return list<string>
     */
    public static function terms(array $posts, string $kind): array
    {
        $field = self::termField($kind);
        $out = [];
        foreach ($posts as $post) {
            foreach (self::termValues($post, $kind) as $name) {
                $slug = self::termSlug($name);
                if (!isset($out[$slug])) {
                    $out[$slug] = $name;
                }
            }
        }
        return array_values($out);
    }

    /**
     * Posts that carry the tag or category, compared by URL slug.
     *
     * @param list<array<string, mixed>> $posts
     * @return list<array<string, mixed>>
     */
    public static function withTerm(array $posts, string $kind, string $name): array
    {
        $slug = self::termSlug($name);
        $out = [];
        foreach ($posts as $post) {
            foreach (self::termValues($post, $kind) as $label) {
                if (self::termSlug($label) === $slug) {
                    $out[] = $post;
                    break;
                }
            }
        }
        return $out;
    }

    /** @return list<string> */
    private static function termValues(array $post, string $kind): array
    {
        return $kind === 'author' ? self::authorsOf($post) : self::labels($post[self::termField($kind)] ?? []);
    }

    public static function termSlug(string $name): string
    {
        $lower = strtr(mb_strtolower(trim($name)), [
            'æ' => 'ae', 'ø' => 'o', 'å' => 'a', 'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'á' => 'a', 'à' => 'a', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o',
            'í' => 'i', 'ñ' => 'n', 'ç' => 'c',
        ]);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $lower), '-');
        return $slug !== '' ? $slug : 'term-' . substr(md5($lower), 0, 8);
    }

    public static function termPath(string $kind, string $name): string
    {
        return 'posts/' . $kind . '/' . self::termSlug($name) . '.html';
    }

    public static function termFeedPath(string $kind, string $name): string
    {
        return 'posts/' . $kind . '/' . self::termSlug($name) . '.xml';
    }

    /**
     * True for files the CMS may turn into a redirect, or remove, once it stops writing them:
     * post pages directly in posts/, and tag and category pages and feeds.
     */
    public static function isRetirable(string $path): bool
    {
        if (preg_match('#^posts/(tag|category|author)/[^/]+\.(html|xml)$#', $path)) {
            return true;
        }
        return (bool) preg_match('#^posts/[^/]+\.html$#', $path) && $path !== 'posts/index.html';
    }
    public static function usesContentSlot(string $html): bool
    {
        return (bool) preg_match('/\{\{\s*slot:content\s*\}\}/', $html);
    }

    /** True when html is the original Post shell, ignoring the baked feed URL. */
    public static function isLegacyPostShell(string $html): bool
    {
        $normalized = preg_replace(
            '#(<link rel="alternate" type="application/rss\+xml" title="\{\{site\.title\}\} posts" href=")[^"]*(">)#',
            '$1FEED$2',
            $html,
            1
        );
        return is_string($normalized) && $normalized === self::legacyPostShell('FEED');
    }

    public static function legacyPostShell(string $feedHref): string
    {
        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>{{page.seo_title}}</title>
  <meta name="description" content="{{page.seo_description}}">
  <meta name="robots" content="{{page.robots}}">
  <link rel="canonical" href="{{page.canonical}}">
  <meta property="og:type" content="article">
  <meta property="og:title" content="{{page.seo_title}}">
  <meta property="og:description" content="{{page.seo_description}}">
  <meta property="og:url" content="{{page.canonical}}">
  {{#if page.og_image}}<meta property="og:image" content="{{page.og_image}}">{{/if}}
  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:title" content="{{page.seo_title}}">
  <meta name="twitter:description" content="{{page.seo_description}}">
  {{#if page.og_image}}<meta name="twitter:image" content="{{page.og_image}}">{{/if}}
  <link rel="alternate" type="application/rss+xml" title="{{site.title}} posts" href="{$feedHref}">
  <script type="application/ld+json">{{{page.json_ld}}}</script>
  <!-- sneeze:css -->
</head>
<body>
  <!-- sneeze:header -->
  <main class="site-main">
    {{slot:content}}
  </main>
  <!-- sneeze:footer -->
  <!-- sneeze:js -->
</body>
</html>
HTML;
    }

    /** Post template html shipped in 1.0.0 and 1.1.0. */
    public static function postTemplateHtmlV1(): string
    {
        return self::documentShell(<<<'HTML'
    <article class="post-article wrap" itemscope itemtype="https://schema.org/BlogPosting">
      <header class="post-article__header">
        <h1 itemprop="headline">{{post.title}}</h1>
        {{#if post.author}}<p class="post-article__meta">{{#if post.author_url}}<a href="{{post.author_url}}">{{post.author}}</a>{{/if}}{{#unless post.author_url}}{{post.author}}{{/unless}}{{#if post.published_at}} · <time datetime="{{post.published_at}}">{{post.published_at}}</time>{{/if}}</p>{{/if}}
        {{#unless post.author}}{{#if post.published_at}}<p class="post-article__meta"><time datetime="{{post.published_at}}">{{post.published_at}}</time></p>{{/if}}{{/unless}}
      </header>
      {{#if post.image}}<figure class="post-article__hero"><img src="{{post.image}}" alt="" itemprop="image"></figure>{{/if}}
      <div class="prose post-article__body" itemprop="articleBody">{{{post.body}}}</div>
      {{#if post.categories}}<p class="post-article__tax">{{#each post.categories}}{{#if index}} · {{/if}}{{this}}{{/each}}{{#each post.tags}} · #{{this}}{{/each}}</p>{{/if}}
      {{#unless post.categories}}{{#if post.tags}}<p class="post-article__tax">{{#each post.tags}}{{#if index}} · {{/if}}#{{this}}{{/each}}</p>{{/if}}{{/unless}}
    </article>
HTML);
    }

    /** Posts template html shipped in 1.1.0. */
    public static function indexTemplateHtmlV2(): string
    {
        return self::documentShell(<<<'HTML'
    <section class="post-list wrap">
      <h1>Posts</h1>
      <div class="post-list__items" data-cms-posts="{{posts_json}}">
        {{#each posts}}
        <article class="post-list__item">
          {{#if image}}<a href="{{href}}"><img src="{{image}}" alt=""></a>{{/if}}
          <h2><a href="{{href}}">{{title}}</a></h2>
          {{#if published_at}}<p><time datetime="{{published_at}}">{{published_at}}</time></p>{{/if}}
          {{#if excerpt}}<p>{{excerpt}}</p>{{/if}}
        </article>
        {{/each}}
      </div>
      <p class="post-list__empty" data-cms-posts-empty hidden>No posts yet.</p>
      <template data-cms-post-item>
        <article class="post-list__item">
          <a data-cms-field="image"><img alt=""></a>
          <h2><a data-cms-field="title"></a></h2>
          <p data-cms-field="date"><time></time></p>
          <p data-cms-field="excerpt"></p>
        </article>
      </template>
    </section>
HTML);
    }

    /** The Posts template as earlier versions created it, before posts.html loaded JSON. */
    public static function legacyIndexTemplateHtml(): string
    {
        return self::documentShell(<<<'HTML'
    <section class="post-list wrap">
      <h1>Posts</h1>
      <div class="post-list__items">
        {{#each posts}}
        <article class="post-list__item">
          {{#if image}}<a href="{{href}}"><img src="{{image}}" alt=""></a>{{/if}}
          <h2><a href="{{href}}">{{title}}</a></h2>
          {{#if published_at}}<p><time datetime="{{published_at}}">{{published_at}}</time></p>{{/if}}
          {{#if excerpt}}<p>{{excerpt}}</p>{{/if}}
        </article>
        {{/each}}
      </div>
    </section>
HTML);
    }

    /** Posts template script shipped in 1.1.0. */
    public static function indexTemplateJsV2(): string
    {
        return <<<'JS'
(function () {
  var list = document.querySelector('[data-cms-posts]');
  var shape = document.querySelector('template[data-cms-post-item]');
  if (!list || !shape || !window.fetch) return;
  var url = list.getAttribute('data-cms-posts');
  if (!url) return;
  var params = new URLSearchParams(window.location.search);
  var tag = (params.get('tag') || '').toLowerCase();
  var category = (params.get('category') || '').toLowerCase();
  var has = function (values, wanted) {
    if (!wanted) return true;
    return (values || []).some(function (value) { return String(value).toLowerCase() === wanted; });
  };
  var field = function (root, name) { return root.querySelector('[data-cms-field="' + name + '"]'); };
  fetch(url, { cache: 'no-cache' }).then(function (response) {
    if (!response.ok) throw new Error('HTTP ' + response.status);
    return response.json();
  }).then(function (data) {
    var posts = (data && data.posts) || [];
    var fragment = document.createDocumentFragment();
    posts.forEach(function (post) {
      if (!has(post.tags, tag) || !has(post.categories, category)) return;
      var item = shape.content.firstElementChild.cloneNode(true);
      var title = field(item, 'title');
      if (title) {
        var titleLink = title.tagName === 'A' ? title : title.querySelector('a');
        (titleLink || title).textContent = post.title || '';
        if (titleLink) titleLink.href = post.href || '#';
      }
      var image = field(item, 'image');
      if (image) {
        var img = image.tagName === 'IMG' ? image : image.querySelector('img');
        if (post.image && img) {
          img.src = post.image;
          if (image.tagName === 'A') image.href = post.href || '#';
        } else {
          image.remove();
        }
      }
      var date = field(item, 'date');
      if (date) {
        var time = date.tagName === 'TIME' ? date : date.querySelector('time');
        if (post.published_at && time) {
          time.textContent = post.published_at;
          time.setAttribute('datetime', post.published_at);
        } else {
          date.remove();
        }
      }
      var excerpt = field(item, 'excerpt');
      if (excerpt) {
        if (post.excerpt) excerpt.textContent = post.excerpt;
        else excerpt.remove();
      }
      fragment.appendChild(item);
    });
    list.replaceChildren(fragment);
    var empty = document.querySelector('[data-cms-posts-empty]');
    if (empty) empty.hidden = list.children.length > 0;
  }).catch(function () {
    // Keep the list that was rendered at publish time.
  });
})();
JS;
    }

    /** Post template css shipped in 1.0.0 and 1.1.0. */
    public static function postTemplateCssV1(): string
    {
        return <<<'CSS'
.post-article { padding: 2.5rem 0 3.5rem; }
.post-article__header { max-width: 42rem; margin: 0 auto 1.75rem; }
.post-article__meta { color: var(--color-muted); font-size: .92rem; margin: .75rem 0 0; }
.post-article__hero { margin: 0 0 1.75rem; border-radius: var(--radius-md); overflow: hidden; }
.post-article__hero img { width: 100%; display: block; }
.post-article__body { max-width: 42rem; margin: 0 auto; }
.post-article__tax { max-width: 42rem; margin: 2rem auto 0; color: var(--color-muted); font-size: .9rem; }
CSS;
    }

    /** Posts template css shipped in 1.0.0 and 1.1.0. */
    public static function indexTemplateCssV1(): string
    {
        return <<<'CSS'
.post-list { padding: 2.5rem 0 3.5rem; }
.post-list__item { padding: 1.25rem 0; border-bottom: 1px solid var(--color-border); }
.post-list__item h2 { margin: 0 0 .35rem; font-size: 1.35rem; }
.post-list__item p { margin: 0; color: var(--color-muted); }
.post-list__item img { border-radius: var(--radius-md); margin-bottom: .75rem; max-height: 12rem; width: 100%; object-fit: cover; }
CSS;
    }

    /**
     * The JSON-LD node of a post: BlogPosting input for PluginApi::jsonLd().
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function postJsonLdData(array $post, string $canonical, string $image, string $siteTitle): array
    {
        $description = trim((string) ($post['seo_description'] ?? ''));
        if ($description === '') {
            $description = trim((string) ($post['excerpt'] ?? ''));
        }
        $author = trim((string) ($post['author_name'] ?? ''));
        return [
            'title' => (string) ($post['title'] ?? ''),
            'description' => $description,
            'published' => (string) ($post['published_at'] ?? $post['created_at'] ?? ''),
            'modified' => (string) ($post['updated_at'] ?? $post['published_at'] ?? ''),
            'url' => $canonical,
            'author' => ['name' => $author !== '' ? $author : $siteTitle, 'url' => trim((string) ($post['author_url'] ?? ''))],
            'image' => $image,
        ];
    }

    /** A JSON-LD node as the text of a script element: no raw "<", so it cannot close the tag. */
    public static function jsonLdText(array $node, array $post = []): string
    {
        $tags = is_array($post['tags'] ?? null) ? $post['tags'] : [];
        if ($tags !== [] && ($node['@type'] ?? '') === 'BlogPosting') {
            $node['keywords'] = implode(', ', array_map('strval', $tags));
        }
        return self::json($node);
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
     * Append CMS URLs to the sitemap.urls value. Entries already there stay, and a loc
     * that is already listed is not added twice.
     *
     * @param list<mixed> $entries
     * @param list<array{loc: string, lastmod: string}> $extra
     * @return list<mixed>
     */
    public static function mergeSitemapUrls(array $entries, array $extra): array
    {
        $entries = array_values($entries);
        $seen = [];
        foreach ($entries as $entry) {
            if (is_array($entry) && is_string($entry['loc'] ?? null)) {
                $seen[$entry['loc']] = true;
            }
        }
        foreach ($extra as $url) {
            if (isset($seen[$url['loc']])) {
                continue;
            }
            $seen[$url['loc']] = true;
            $entries[] = $url;
        }
        return $entries;
    }

    /**
     * @param list<mixed> $urls
     */
    public static function sitemapXml(array $urls): string
    {
        $body = '';
        foreach ($urls as $url) {
            if (!is_array($url) || !is_string($url['loc'] ?? null) || $url['loc'] === '') {
                continue;
            }
            $loc = self::esc($url['loc']);
            $last = self::esc(substr(is_scalar($url['lastmod'] ?? null) ? (string) $url['lastmod'] : '', 0, 10));
            $body .= "<url><loc>{$loc}</loc><lastmod>{$last}</lastmod></url>\n";
        }
        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n"
            . $body
            . "</urlset>\n";
    }

    /** $head is extra markup after the feed link; templates from before it existed pass none. */
    public static function documentShell(string $main, string $head = ''): string
    {
        $main = rtrim($main);
        $head = $head === '' ? '' : "\n  " . $head;
        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>{{page.seo_title}}</title>
  <meta name="description" content="{{page.seo_description}}">
  <meta name="robots" content="{{page.robots}}">
  <link rel="canonical" href="{{page.canonical}}">
  <meta property="og:type" content="article">
  <meta property="og:title" content="{{page.seo_title}}">
  <meta property="og:description" content="{{page.seo_description}}">
  <meta property="og:url" content="{{page.canonical}}">
  {{#if page.og_image}}<meta property="og:image" content="{{page.og_image}}">{{/if}}
  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:title" content="{{page.seo_title}}">
  <meta name="twitter:description" content="{{page.seo_description}}">
  {{#if page.og_image}}<meta name="twitter:image" content="{{page.og_image}}">{{/if}}
  <link rel="alternate" type="application/rss+xml" title="{{site.title}} posts" href="{{site.web_base}}feed.xml">{$head}
  <script type="application/ld+json">{{{page.json_ld}}}</script>
  <!-- sneeze:css -->
</head>
<body>
  <!-- sneeze:header -->
  <main class="site-main">
{$main}
  </main>
  <!-- sneeze:footer -->
  <!-- sneeze:js -->
</body>
</html>
HTML;
    }

    /** @return list<string> */
    private static function labels(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            $item = trim((string) $item);
            if ($item !== '') {
                $out[] = $item;
            }
        }
        return $out;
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
