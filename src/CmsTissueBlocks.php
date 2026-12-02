<?php

declare(strict_types=1);

/**
 * Data for the tissue-* blocks. Every value goes to Sneeze's {{ }} (escaped) or is a plain
 * number or flag; nothing here builds markup, so a title with HTML in it cannot break a page.
 */
trait CmsTissueBlocks
{
    /** Words a minute for "time to read". */
    public const WPM = 200;

    /**
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $items
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    private static function tissue(string $kind, array $data, array $items, callable $termHref, array $ctx): array
    {
        switch ($kind) {
            case self::POSTS_LIST:
            case self::LATEST_COMPACT:
                return self::postsList($kind, $data, $items, $termHref, $ctx);
            case self::PAGINATION:
                return self::pagination($data, $items, $ctx);
            case self::POST_FIELD:
                return self::postField($data, $termHref, $ctx);
            case self::POST_NAV:
                $older = is_array($ctx['older'] ?? null) ? $ctx['older'] : null;
                $newer = is_array($ctx['newer'] ?? null) ? $ctx['newer'] : null;
                $data['older'] = $older;
                $data['newer'] = $newer;
                $data['has_older'] = $older !== null;
                $data['has_newer'] = $newer !== null;
                $data['has_nav'] = $older !== null || $newer !== null;
                $data['older_label'] = trim((string) ($data['older_label'] ?? '')) ?: 'Older post';
                $data['newer_label'] = trim((string) ($data['newer_label'] ?? '')) ?: 'Newer post';
                return $data;
            case self::CATEGORIES:
                return self::termList($data, $items, $termHref, 'category', false);
            case self::TERMS:
                $choice = strtolower(trim((string) ($data['kind'] ?? '')));
                return self::termList($data, $items, $termHref, $choice === 'categories' ? 'category' : ($choice === 'authors' ? 'author' : 'tag'), false);
            case self::TAG_CLOUD:
                $choice = strtolower(trim((string) ($data['kind'] ?? '')));
                return self::termList($data, $items, $termHref, $choice === 'categories' ? 'category' : 'tag', true);
            case self::ARCHIVES:
                return self::archive($data, $items);
            case self::TITLE:
                return self::title($data, $ctx);
            case self::TOC:
                $toc = is_array($ctx['toc'] ?? null) ? array_values($ctx['toc']) : [];
                $min = max(1, (int) ($data['min'] ?? 0) ?: 2);
                $show = count($toc) >= $min;
                $data['items'] = $show ? array_map(static fn (array $h): array => [
                    'text' => (string) $h['text'],
                    'href' => (string) $h['href'],
                    'level' => (int) $h['level'],
                    'indent' => 'tissue-toc-l' . (int) $h['level'],
                ], $toc) : [];
                $data['has_items'] = $show;
                $data['label'] = trim((string) ($data['label'] ?? '')) ?: 'Contents';
                return $data;
        }
        return $data;
    }

    /** Posts matching a block's tag, category and order fields. @return list<array<string, mixed>> */
    public static function query(array $data, array $items): array
    {
        $order = strtolower(trim((string) ($data['order'] ?? '')));
        $matching = array_values($items);
        foreach (['tag' => 'tags', 'category' => 'categories'] as $field => $list) {
            $want = trim((string) ($data[$field] ?? ''));
            if ($want === '') {
                continue;
            }
            $slug = CmsPublish::termSlug($want);
            $matching = array_values(array_filter($matching, static function (array $item) use ($list, $slug): bool {
                foreach ((array) ($item[$list] ?? []) as $name) {
                    if (CmsPublish::termSlug((string) $name) === $slug) {
                        return true;
                    }
                }
                return false;
            }));
        }
        if (str_starts_with($order, 'oldest')) {
            usort($matching, static fn (array $a, array $b): int => strcmp((string) ($a['published_at'] ?? ''), (string) ($b['published_at'] ?? '')));
        } elseif (str_starts_with($order, 'title')) {
            usort($matching, static fn (array $a, array $b): int => strcasecmp((string) ($a['title'] ?? ''), (string) ($b['title'] ?? '')));
        } else {
            $matching = CmsPublish::pinnedFirst($matching);
        }
        return $matching;
    }

    /** Posts one block shows, between 1 and MAX_COUNT. */
    public static function count(array $data, int $default = 6): int
    {
        $n = (int) ($data['count'] ?? 0);
        return $n > 0 ? min($n, self::MAX_COUNT) : $default;
    }

    /** Pages a paginated list needs, at least one. */
    public static function pageCount(array $listData, array $items): int
    {
        return max(1, (int) ceil(count(self::query($listData, $items)) / self::count($listData)));
    }

    /** True when a block is a posts list with pagination switched on. */
    public static function paginates(array $data): bool
    {
        return strtolower(trim((string) ($data['paginate'] ?? 'No'))) === 'yes';
    }

    /**
     * The first paginated posts list in a block tree: its data.
     *
     * @param list<mixed> $blocks
     * @return array<string, mixed>|null
     */
    public static function paginatedList(array $blocks): ?array
    {
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $slug = (string) ($block['block_type']['slug'] ?? $block['slug'] ?? $block['type_slug'] ?? '');
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            if (self::kind($slug) === self::POSTS_LIST && self::paginates($data)) {
                return $data;
            }
            if (is_array($block['children'] ?? null) && ($found = self::paginatedList($block['children'])) !== null) {
                return $found;
            }
        }
        return null;
    }

    /** @return array<string, mixed> */
    private static function postsList(string $kind, array $data, array $items, callable $termHref, array $ctx): array
    {
        $compact = $kind === self::LATEST_COMPACT;
        if ($compact) {
            $data['count'] = ($data['count'] ?? '') === '' ? 5 : $data['count'];
            $data += ['show_image' => 'No', 'show_excerpt' => 'No', 'show_date' => 'Yes', 'show_author' => 'No'];
        }
        $matching = self::query($data, $items);
        $count = self::count($data, $compact ? 5 : 6);
        $total = count($matching);
        $pages = 1;
        $page = 1;
        if (!$compact && self::paginates($data)) {
            $pages = max(1, (int) ceil($total / $count));
            $page = min(max(1, (int) ($ctx['page'] ?? 1)), $pages);
        }
        $rows = [];
        foreach (array_slice($matching, ($page - 1) * $count, $count) as $item) {
            $rows[] = self::row($item, $termHref);
        }
        $flags = ['image', 'excerpt', 'date', 'author'];
        foreach ($flags as $flag) {
            $data['show_' . $flag] = self::yes($data['show_' . $flag] ?? ($flag === 'author' ? 'No' : 'Yes'));
        }
        $data['posts'] = $rows;
        $data['has_posts'] = $rows !== [];
        $data['page'] = $page;
        $data['pages'] = $pages;
        return $data;
    }

    /**
     * A list item with the keys blocks document: title, url, excerpt, image, date, author, categories.
     *
     * @param array<string, mixed> $item a CmsPublish::indexItem row
     * @return array<string, mixed>
     */
    private static function row(array $item, callable $termHref): array
    {
        $item['url'] = (string) ($item['href'] ?? '');
        $item['category_links'] = array_map(static fn (string $n): array => ['name' => $n, 'href' => $termHref('category', $n)], array_map('strval', (array) ($item['categories'] ?? [])));
        $item['tag_links'] = array_map(static fn (string $n): array => ['name' => $n, 'href' => $termHref('tag', $n)], array_map('strval', (array) ($item['tags'] ?? [])));
        $item['category_text'] = implode(', ', array_map('strval', (array) ($item['categories'] ?? [])));
        return $item;
    }

    /** @return array<string, mixed> */
    private static function pagination(array $data, array $items, array $ctx): array
    {
        $list = is_array($ctx['list'] ?? null) ? $ctx['list'] : null;
        $href = is_callable($ctx['page_href'] ?? null) ? $ctx['page_href'] : static fn (int $n): string => '';
        $pages = $list === null ? 1 : self::pageCount($list, $items);
        $current = min(max(1, (int) ($ctx['page'] ?? 1)), $pages);
        $links = [];
        $last = 0;
        foreach (range(1, $pages) as $n) {
            if ($n !== 1 && $n !== $pages && abs($n - $current) > 2) {
                continue;
            }
            if ($last !== 0 && $n - $last > 1) {
                $links[] = ['gap' => true, 'n' => 0, 'href' => '', 'is_current' => false];
            }
            $links[] = ['gap' => false, 'n' => $n, 'href' => $href($n), 'is_current' => $n === $current];
            $last = $n;
        }
        $mode = strtolower(trim((string) ($data['style'] ?? '')));
        $data['show_numbers'] = !str_starts_with($mode, 'previous');
        $data['show_prev_next'] = !str_starts_with($mode, 'numbered');
        $data['links'] = $links;
        $data['has_pages'] = $pages > 1;
        $data['current'] = $current;
        $data['total'] = $pages;
        $data['has_prev'] = $current > 1;
        $data['has_next'] = $current < $pages;
        $data['prev_href'] = $current > 1 ? $href($current - 1) : '';
        $data['next_href'] = $current < $pages ? $href($current + 1) : '';
        $data['prev_label'] = trim((string) ($data['prev_label'] ?? '')) ?: 'Newer posts';
        $data['next_label'] = trim((string) ($data['next_label'] ?? '')) ?: 'Older posts';
        return $data;
    }

    /** @return array<string, mixed> */
    private static function postField(array $data, callable $termHref, array $ctx): array
    {
        $post = is_array($ctx['post'] ?? null) ? $ctx['post'] : null;
        $map = [
            'title' => 'is_title', 'excerpt' => 'is_excerpt', 'featured image' => 'is_image', 'date' => 'is_date',
            'modified date' => 'is_modified', 'author name' => 'is_author', 'author bio' => 'is_bio',
            'categories' => 'is_categories', 'tags' => 'is_tags', 'time to read' => 'is_time', 'read more link' => 'is_more',
        ];
        $field = strtolower(trim((string) ($data['field'] ?? 'Title')));
        $field = isset($map[$field]) ? $field : 'title';
        foreach ($map as $flag) {
            $data[$flag] = false;
        }
        $data[$map[$field]] = true;
        $data['text'] = '';
        $data['href'] = '';
        $data['image'] = '';
        $data['datetime'] = '';
        $data['items'] = [];
        $data['label'] = trim((string) ($data['label'] ?? '')) ?: 'Read more';
        $data['tag'] = in_array((string) ($data['heading_level'] ?? ''), ['h1', 'h2', 'h3', 'h4'], true) ? (string) $data['heading_level'] : 'h2';
        $data['is_h1'] = $data['tag'] === 'h1';
        $data['is_h2'] = $data['tag'] === 'h2';
        $data['is_h3'] = $data['tag'] === 'h3';
        $data['is_h4'] = $data['tag'] === 'h4';
        $data['link_title'] = self::yes($data['link_title'] ?? 'No');
        if ($post !== null) {
            $href = (string) ($post['href'] ?? '');
            switch ($field) {
                case 'title':
                    $data['text'] = (string) ($post['title'] ?? '');
                    $data['href'] = $href;
                    break;
                case 'excerpt':
                    $data['text'] = (string) ($post['excerpt'] ?? '');
                    break;
                case 'featured image':
                    $data['image'] = (string) ($post['image'] ?? '');
                    $data['text'] = (string) ($post['image_alt'] ?? '');
                    break;
                case 'date':
                    $data['text'] = (string) ($post['date'] ?? '');
                    $data['datetime'] = (string) ($post['datetime'] ?? '');
                    break;
                case 'modified date':
                    $data['text'] = (string) ($post['modified'] ?? '');
                    $data['datetime'] = (string) ($post['modified_datetime'] ?? '');
                    break;
                case 'author name':
                    $data['text'] = (string) ($post['author'] ?? '');
                    break;
                case 'author bio':
                    $data['text'] = (string) ($post['author_bio'] ?? '');
                    break;
                case 'categories':
                case 'tags':
                    $kind = $field === 'tags' ? 'tag' : 'category';
                    $data['items'] = array_map(static fn (string $n): array => ['name' => $n, 'href' => $termHref($kind, $n)], array_map('strval', (array) ($post[$field] ?? [])));
                    break;
                case 'time to read':
                    $minutes = max(1, (int) ceil((int) ($post['words'] ?? 0) / self::WPM));
                    $data['text'] = $minutes . ' min read';
                    break;
                case 'read more link':
                    $data['href'] = $href;
                    $data['text'] = $data['label'];
                    break;
            }
        }
        $data['has_value'] = $data['text'] !== '' || $data['image'] !== '' || $data['items'] !== [];
        if ($data['is_image'] && $data['image'] === '') {
            $data['has_value'] = false;
        }
        $data['has_href'] = $data['href'] !== '';
        return $data;
    }

    /**
     * Terms with counts, for the category list, term list and tag cloud.
     *
     * @return array<string, mixed>
     */
    private static function termList(array $data, array $items, callable $termHref, string $termKind, bool $cloud): array
    {
        $field = ['tag' => 'tags', 'category' => 'categories', 'author' => 'authors'][$termKind];
        $counts = [];
        $names = [];
        foreach ($items as $item) {
            $values = $termKind === 'author' ? CmsPublish::authorsOf(['author_name' => $item['author'] ?? '', 'coauthors' => $item['coauthors'] ?? []]) : (array) ($item[$field] ?? []);
            foreach ($values as $name) {
                $slug = CmsPublish::termSlug((string) $name);
                $names[$slug] ??= (string) $name;
                $counts[$slug] = ($counts[$slug] ?? 0) + 1;
            }
        }
        $terms = [];
        foreach ($names as $slug => $name) {
            $terms[] = ['name' => $name, 'href' => $termHref($termKind, $name), 'has_href' => $termHref($termKind, $name) !== '', 'count' => $counts[$slug]];
        }
        usort($terms, static fn (array $a, array $b): int => [$b['count'], mb_strtolower($a['name'])] <=> [$a['count'], mb_strtolower($b['name'])]);
        $limit = (int) ($data['limit'] ?? 0);
        $terms = array_slice($terms, 0, $limit > 0 ? min($limit, 200) : ($cloud ? 60 : 100));
        if ($cloud) {
            $min = $terms === [] ? 0 : min(array_column($terms, 'count'));
            $max = $terms === [] ? 0 : max(array_column($terms, 'count'));
            foreach ($terms as &$term) {
                $step = $max === $min ? 3 : 1 + (int) round(($term['count'] - $min) / ($max - $min) * 4);
                $term['weight'] = $step;
                $term['class'] = 'tissue-cloud-' . $step;
            }
            unset($term);
            usort($terms, static fn (array $a, array $b): int => mb_strtolower($a['name']) <=> mb_strtolower($b['name']));
        }
        $data['terms'] = $terms;
        $data['has_terms'] = $terms !== [];
        $data['show_counts'] = self::yes($data['counts'] ?? ($cloud ? 'No' : 'Yes'));
        $data['term_kind'] = $termKind;
        return $data;
    }

    /** @return array<string, mixed> */
    private static function archive(array $data, array $items): array
    {
        $byYear = strtolower(trim((string) ($data['group'] ?? ''))) === 'year';
        $groups = [];
        foreach ($items as $item) {
            $stamp = CmsPublish::timestamp($item['published_at'] ?? null);
            if ($stamp === null) {
                continue;
            }
            $key = date($byYear ? 'Y' : 'Y-m', $stamp);
            $groups[$key] ??= ['key' => $key, 'label' => $byYear ? date('Y', $stamp) : date('F Y', $stamp), 'posts' => []];
            $groups[$key]['posts'][] = $item;
        }
        krsort($groups);
        foreach ($groups as &$group) {
            $group['count'] = count($group['posts']);
        }
        unset($group);
        $data['groups'] = array_values($groups);
        $data['has_groups'] = $groups !== [];
        $data['show_posts'] = self::yes($data['list_posts'] ?? 'No');
        $data['show_counts'] = self::yes($data['counts'] ?? 'Yes');
        return $data;
    }

    /**
     * Archive title ("Category: News") and query title ("News") for a term page. The term comes
     * from the page around the block, or from the block's own Kind and Name fields.
     *
     * @return array<string, mixed>
     */
    private static function title(array $data, array $ctx): array
    {
        $term = is_array($ctx['term'] ?? null) ? $ctx['term'] : null;
        if ($term === null && trim((string) ($data['term'] ?? '')) !== '') {
            $kind = strtolower(trim((string) ($data['kind'] ?? '')));
            $term = ['kind' => in_array($kind, ['category', 'author'], true) ? $kind : 'tag', 'name' => trim((string) $data['term'])];
        }
        $queryTitle = strtolower(trim((string) ($data['title_kind'] ?? ''))) === 'query title';
        $fallback = trim((string) ($data['fallback'] ?? '')) ?: 'Posts';
        $text = $fallback;
        if ($term !== null) {
            $label = ['tag' => 'Tag', 'category' => 'Category', 'author' => 'Author'][$term['kind']] ?? 'Tag';
            $text = $queryTitle ? (string) $term['name'] : $label . ': ' . $term['name'];
        }
        $level = in_array((string) ($data['level'] ?? ''), ['h1', 'h2', 'h3'], true) ? (string) $data['level'] : 'h1';
        $data['text'] = $text;
        $data['is_h1'] = $level === 'h1';
        $data['is_h2'] = $level === 'h2';
        $data['is_h3'] = $level === 'h3';
        $data['has_term'] = $term !== null;
        return $data;
    }
}
