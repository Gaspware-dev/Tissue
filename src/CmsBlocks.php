<?php

declare(strict_types=1);

/**
 * Dynamic blocks any Sneeze page can use: Latest posts, Tag list, and Archive. Their data is
 * filled in at compile time (the render callback of registerBlockType()), so
 * a page that uses one shows the posts as they were at its last publish.
 */
final class CmsBlocks
{
    use CmsTissueBlocks;

    public const LATEST = 'cms_latest_posts';
    public const TAGS = 'cms_tag_list';
    public const ARCHIVE = 'cms_archive';

    // Tissue blocks (3.0.0). Slugs carry the tissue- prefix.
    public const POSTS_LIST = 'tissue_posts_list';
    public const LATEST_COMPACT = 'tissue_latest_posts';
    public const PAGINATION = 'tissue_pagination';
    public const POST_FIELD = 'tissue_post_field';
    public const POST_NAV = 'tissue_post_nav';
    public const CATEGORIES = 'tissue_categories';
    public const TERMS = 'tissue_terms';
    public const TAG_CLOUD = 'tissue_tag_cloud';
    public const ARCHIVES = 'tissue_archives';
    public const TITLE = 'tissue_archive_title';
    public const TOC = 'tissue_toc';

    /** Most posts one block lists. */
    public const MAX_COUNT = 50;

    /** Block slugs, compared the way CmsStore::blockSlug normalises them. */
    public static function kind(string $slug): ?string
    {
        $slug = CmsStore::blockSlug($slug);
        // Sneeze stores code-shipped types as "cms-<slug>": cms-tissue-toc is tissue-toc.
        if (str_starts_with($slug, 'cms-tissue-')) {
            $slug = substr($slug, 4);
        }
        return match ($slug) {
            'cms-latest-posts' => self::LATEST,
            'cms-tag-list' => self::TAGS,
            'cms-archive' => self::ARCHIVE,
            'tissue-posts-list' => self::POSTS_LIST,
            'tissue-latest-posts' => self::LATEST_COMPACT,
            'tissue-pagination' => self::PAGINATION,
            'tissue-post-field' => self::POST_FIELD,
            'tissue-post-nav' => self::POST_NAV,
            'tissue-categories' => self::CATEGORIES,
            'tissue-terms' => self::TERMS,
            'tissue-tag-cloud' => self::TAG_CLOUD,
            'tissue-archives' => self::ARCHIVES,
            'tissue-archive-title' => self::TITLE,
            'tissue-toc' => self::TOC,
            default => null,
        };
    }

    /** True for every CMS block whose content comes from posts, including the older CMS list. */
    public static function showsPosts(string $slug): bool
    {
        return self::kind($slug) !== null || CmsStore::isListSlug($slug);
    }

    /**
     * True when a block tree has a block that lists posts.
     *
     * @param list<mixed> $blocks
     */
    public static function treeShowsPosts(array $blocks): bool
    {
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $slug = (string) ($block['block_type']['slug'] ?? $block['slug'] ?? $block['type_slug'] ?? '');
            if ($slug !== '' && self::showsPosts($slug)) {
                return true;
            }
            if (is_array($block['children'] ?? null) && self::treeShowsPosts($block['children'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Data for one dynamic block.
     *
     * @param array<string, mixed> $data the block's own fields
     * @param list<array<string, mixed>> $items listed posts as CmsPublish::indexItem rows, newest first
     * @param callable(string, string): string $termHref link for a tag or category
     * @param array<string, mixed> $ctx what the page around the block knows: post, older, newer, toc,
     *        term, page (number), page_href (callable), list (the page's paginated list block data)
     * @return array<string, mixed>
     */
    public static function data(string $kind, array $data, array $items, callable $termHref, string $postsUrl, array $ctx = []): array
    {
        $data['posts_url'] = $postsUrl;
        if (str_starts_with($kind, 'tissue_')) {
            return self::tissue($kind, $data, $items, $termHref, $ctx);
        }
        if ($kind === self::LATEST) {
            // Pinned posts come first, then the newest.
            $matching = CmsPublish::pinnedFirst($items);
            foreach (['tag' => 'tags', 'category' => 'categories'] as $field => $list) {
                $want = trim((string) ($data[$field] ?? ''));
                if ($want !== '') {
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
            }
            $limit = (int) ($data['limit'] ?? 0);
            $limit = $limit > 0 ? min($limit, 50) : 3;
            $data['posts'] = array_slice($matching, 0, $limit);
            $data['has_posts'] = $data['posts'] !== [];
            $data['show_image'] = self::yes($data['images'] ?? 'Yes');
            $data['show_date'] = self::yes($data['dates'] ?? 'Yes');
            $data['show_excerpt'] = self::yes($data['excerpts'] ?? 'Yes');
            return $data;
        }
        if ($kind === self::TAGS) {
            $termKind = strtolower(trim((string) ($data['kind'] ?? ''))) === 'categories' ? 'category' : 'tag';
            $field = $termKind === 'tag' ? 'tags' : 'categories';
            $counts = [];
            $names = [];
            foreach ($items as $item) {
                foreach ((array) ($item[$field] ?? []) as $name) {
                    $slug = CmsPublish::termSlug((string) $name);
                    $names[$slug] ??= (string) $name;
                    $counts[$slug] = ($counts[$slug] ?? 0) + 1;
                }
            }
            $terms = [];
            foreach ($names as $slug => $name) {
                $terms[] = ['name' => $name, 'href' => $termHref($termKind, $name), 'count' => $counts[$slug]];
            }
            usort($terms, static fn (array $a, array $b): int => [$b['count'], mb_strtolower($a['name'])] <=> [$a['count'], mb_strtolower($b['name'])]);
            $data['terms'] = $terms;
            $data['has_terms'] = $terms !== [];
            $data['show_counts'] = self::yes($data['counts'] ?? 'Yes');
            $data['is_tags'] = $termKind === 'tag';
            return $data;
        }
        // Archive: posts grouped by month or year, newest first.
        $byYear = strtolower(trim((string) ($data['group'] ?? ''))) === 'year';
        $groups = [];
        foreach ($items as $item) {
            $stamp = CmsPublish::timestamp($item['published_at'] ?? null);
            if ($stamp === null) {
                continue;
            }
            $key = date($byYear ? 'Y' : 'Y-m', $stamp);
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'key' => $key,
                    'label' => $byYear ? date('Y', $stamp) : self::monthLabel($stamp),
                    'posts' => [],
                ];
            }
            $groups[$key]['posts'][] = $item;
        }
        krsort($groups);
        foreach ($groups as &$group) {
            $group['count'] = count($group['posts']);
        }
        unset($group);
        $data['groups'] = array_values($groups);
        $data['has_groups'] = $groups !== [];
        $data['show_posts'] = self::yes($data['list_posts'] ?? 'Yes');
        return $data;
    }

    private static function yes(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return !in_array(strtolower(trim((string) $value)), ['no', 'false', '0', 'off'], true);
    }

    private static function monthLabel(int $stamp): string
    {
        return date('F Y', $stamp);
    }

    /** @return list<array<string, mixed>> block types for registerBlockTypes */
    public static function definitions(): array
    {
        return [
            ...CmsTissueBlockDefs::all(),
            [
                'name' => 'Latest posts',
                'slug' => self::LATEST,
                'category' => 'cms',
                'icon' => '✎',
                'schema' => [
                    'fields' => [
                        ['name' => 'heading', 'label' => 'Heading', 'type' => 'text'],
                        ['name' => 'limit', 'label' => 'How many posts', 'type' => 'number'],
                        ['name' => 'tag', 'label' => 'Only posts with this tag', 'type' => 'text'],
                        ['name' => 'category', 'label' => 'Only posts in this category', 'type' => 'text'],
                        ['name' => 'images', 'label' => 'Show images', 'type' => 'select', 'options' => ['Yes', 'No']],
                        ['name' => 'dates', 'label' => 'Show dates', 'type' => 'select', 'options' => ['Yes', 'No']],
                        ['name' => 'excerpts', 'label' => 'Show excerpts', 'type' => 'select', 'options' => ['Yes', 'No']],
                        ['name' => 'more_label', 'label' => 'Link to all posts (empty hides it)', 'type' => 'text'],
                    ],
                    'slots' => [],
                ],
                'html' => <<<'HTML'
<section class="cms-latest wrap">
  {{#if heading}}<h2>{{heading}}</h2>{{/if}}
  {{#if has_posts}}<div class="cms-latest__items">
    {{#each posts}}
    <article class="cms-latest__item">
      {{#if show_image}}{{#if image}}<a class="cms-latest__media" href="{{href}}"><img src="{{image}}" alt="" loading="lazy" decoding="async"></a>{{/if}}{{/if}}
      <h3><a href="{{href}}">{{title}}</a></h3>
      {{#if show_date}}{{#if date}}<p class="cms-latest__date"><time datetime="{{datetime}}">{{date}}</time></p>{{/if}}{{/if}}
      {{#if show_excerpt}}{{#if excerpt}}<p class="cms-latest__excerpt">{{excerpt}}</p>{{/if}}{{/if}}
    </article>
    {{/each}}
  </div>{{/if}}
  {{#unless has_posts}}<p class="cms-latest__empty">No posts yet.</p>{{/unless}}
  {{#if more_label}}<p class="cms-latest__more"><a href="{{posts_url}}">{{more_label}}</a></p>{{/if}}
</section>
HTML,
                'css' => <<<'CSS'
.cms-latest { padding: 2rem 0; }
.cms-latest__items { display: grid; gap: 1.5rem; grid-template-columns: repeat(auto-fill, minmax(15rem, 1fr)); }
.cms-latest__media { display: block; margin-bottom: .75rem; }
.cms-latest__media img { display: block; width: 100%; aspect-ratio: 16 / 10; object-fit: cover; border-radius: var(--radius-md); }
.cms-latest__item h3 { margin: 0 0 .35rem; font-size: 1.15rem; }
.cms-latest__item p { margin: 0 0 .25rem; color: var(--color-muted); }
.cms-latest__more { margin-top: 1.25rem; }
CSS,
                'js' => '',
            ],
            [
                'name' => 'Tag list',
                'slug' => self::TAGS,
                'category' => 'cms',
                'icon' => '#',
                'schema' => [
                    'fields' => [
                        ['name' => 'heading', 'label' => 'Heading', 'type' => 'text'],
                        ['name' => 'kind', 'label' => 'List', 'type' => 'select', 'options' => ['Tags', 'Categories']],
                        ['name' => 'counts', 'label' => 'Show post counts', 'type' => 'select', 'options' => ['Yes', 'No']],
                    ],
                    'slots' => [],
                ],
                'html' => <<<'HTML'
<nav class="cms-terms wrap" aria-label="{{#if heading}}{{heading}}{{/if}}{{#unless heading}}Tags{{/unless}}">
  {{#if heading}}<h2>{{heading}}</h2>{{/if}}
  {{#if has_terms}}<ul class="cms-terms__list">
    {{#each terms}}<li><a href="{{href}}" rel="tag">{{name}}</a>{{#if show_counts}} <span class="cms-terms__count">{{count}}</span>{{/if}}</li>{{/each}}
  </ul>{{/if}}
</nav>
HTML,
                'css' => <<<'CSS'
.cms-terms { padding: 1.5rem 0; }
.cms-terms__list { list-style: none; padding: 0; margin: 0; display: flex; flex-wrap: wrap; gap: .5rem; }
.cms-terms__list a { display: inline-block; padding: .25rem .7rem; border: 1px solid var(--color-border); border-radius: 999px; text-decoration: none; }
.cms-terms__count { color: var(--color-muted); font-size: .85em; }
CSS,
                'js' => '',
            ],
            [
                'name' => 'Post archive',
                'slug' => self::ARCHIVE,
                'category' => 'cms',
                'icon' => '▤',
                'schema' => [
                    'fields' => [
                        ['name' => 'heading', 'label' => 'Heading', 'type' => 'text'],
                        ['name' => 'group', 'label' => 'Group by', 'type' => 'select', 'options' => ['Month', 'Year']],
                        ['name' => 'list_posts', 'label' => 'List the posts', 'type' => 'select', 'options' => ['Yes', 'No']],
                    ],
                    'slots' => [],
                ],
                'html' => <<<'HTML'
<section class="cms-archive wrap">
  {{#if heading}}<h2>{{heading}}</h2>{{/if}}
  {{#each groups}}
  <details class="cms-archive__group" open>
    <summary>{{label}} <span class="cms-archive__count">{{count}}</span></summary>
    {{#if show_posts}}<ul>{{#each posts}}<li><a href="{{href}}">{{title}}</a> <time datetime="{{datetime}}">{{date}}</time></li>{{/each}}</ul>{{/if}}
  </details>
  {{/each}}
</section>
HTML,
                'css' => <<<'CSS'
.cms-archive { padding: 2rem 0; }
.cms-archive__group { padding: .5rem 0; border-bottom: 1px solid var(--color-border); }
.cms-archive__group summary { cursor: pointer; font-weight: 600; }
.cms-archive__count { color: var(--color-muted); font-weight: 400; font-size: .85em; }
.cms-archive__group ul { margin: .5rem 0 .25rem; padding-left: 1.1rem; }
.cms-archive__group time { color: var(--color-muted); font-size: .85rem; margin-left: .35rem; }
CSS,
                'js' => '',
            ],
        ];
    }
}
