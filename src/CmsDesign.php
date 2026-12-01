<?php

declare(strict_types=1);

/**
 * How post pages look: layout options anyone can set from the CMS Design tab, the default
 * Post and Posts templates that read them, and the field reference shown beside the code.
 */
class CmsDesign
{
    public const KINDS = ['post', 'posts'];

    /**
     * Options in the order the Design tab shows them. kind "both" shows on both pages.
     *
     * @return list<array{key: string, kind: string, in_body?: bool, label: string, type: string, default: mixed, choices?: list<array{value: string, label: string}>, help?: string, min?: int, max?: int}>
     */
    public static function schema(): array
    {
        return [
            ['key' => 'post_width', 'kind' => 'post', 'label' => 'Text width', 'type' => 'select', 'default' => 'narrow', 'choices' => [
                ['value' => 'narrow', 'label' => 'Narrow (easy reading)'],
                ['value' => 'wide', 'label' => 'Wide'],
            ]],
            ['key' => 'post_show_back', 'kind' => 'post', 'label' => 'Link back to the post list', 'type' => 'checkbox', 'default' => true],
            ['key' => 'post_back_label', 'kind' => 'post', 'label' => 'Back link text', 'type' => 'text', 'default' => 'All posts'],
            ['key' => 'post_show_meta', 'kind' => 'post', 'label' => 'Show author and date', 'type' => 'checkbox', 'default' => true],
            ['key' => 'post_show_reading_time', 'kind' => 'post', 'label' => 'Show reading time', 'type' => 'checkbox', 'default' => true],
            ['key' => 'post_show_image', 'kind' => 'post', 'label' => 'Show featured image', 'type' => 'checkbox', 'default' => true],
            ['key' => 'post_show_tags', 'kind' => 'post', 'label' => 'Show categories and tags', 'type' => 'checkbox', 'default' => true],
            ['key' => 'post_show_nav', 'kind' => 'post', 'label' => 'Links to the older and newer post', 'type' => 'checkbox', 'default' => true],
            ['key' => 'nav_older_label', 'kind' => 'post', 'label' => 'Older post label', 'type' => 'text', 'default' => '← Older post'],
            ['key' => 'nav_newer_label', 'kind' => 'post', 'label' => 'Newer post label', 'type' => 'text', 'default' => 'Newer post →'],
            ['key' => 'post_show_related', 'kind' => 'post', 'label' => 'Show related posts', 'type' => 'checkbox', 'default' => true, 'help' => 'Up to three posts that share a tag or category, otherwise the latest posts.'],
            ['key' => 'related_heading', 'kind' => 'post', 'label' => 'Related posts heading', 'type' => 'text', 'default' => 'Related posts'],
            ['key' => 'post_show_series', 'kind' => 'post', 'label' => 'Show the series box', 'type' => 'checkbox', 'default' => true, 'help' => 'On posts in a series: which part this is, every part, and links to the previous and next part.'],
            ['key' => 'series_label', 'kind' => 'post', 'label' => 'Series text', 'type' => 'text', 'default' => 'Part {n} of {total} in “{series}”', 'help' => '{n} is this part, {total} the number of parts, {series} the series name.'],
            ['key' => 'series_previous_label', 'kind' => 'post', 'label' => 'Previous part label', 'type' => 'text', 'default' => '← Previous part'],
            ['key' => 'series_next_label', 'kind' => 'post', 'label' => 'Next part label', 'type' => 'text', 'default' => 'Next part →'],
            ['key' => 'post_anchors', 'kind' => 'post', 'in_body' => true, 'label' => 'Link icons on headings', 'type' => 'checkbox', 'default' => true, 'help' => 'Every heading gets an address, so a section can be linked to.'],
            ['key' => 'post_toc', 'kind' => 'post', 'in_body' => true, 'label' => 'Table of contents', 'type' => 'select', 'default' => 'off', 'choices' => [
                ['value' => 'off', 'label' => 'Off'],
                ['value' => 'auto', 'label' => 'On posts with enough headings'],
            ]],
            ['key' => 'toc_label', 'kind' => 'post', 'in_body' => true, 'label' => 'Table of contents heading', 'type' => 'text', 'default' => 'Contents'],
            ['key' => 'toc_min', 'kind' => 'post', 'in_body' => true, 'label' => 'Headings needed for a table of contents', 'type' => 'number', 'default' => 3, 'min' => 1, 'max' => 20],
            ['key' => 'post_progress', 'kind' => 'post', 'in_body' => true, 'label' => 'Reading progress bar', 'type' => 'checkbox', 'default' => false, 'help' => 'A thin bar at the top of the page that fills as the visitor scrolls.'],
            ['key' => 'post_share', 'kind' => 'post', 'in_body' => true, 'label' => 'Share links', 'type' => 'checkbox', 'default' => false, 'help' => 'Plain links to share the post. The Mastodon link uses the server set in Plugins, CMS settings.'],
            ['key' => 'share_services', 'kind' => 'post', 'in_body' => true, 'label' => 'Share links to show', 'type' => 'text', 'default' => 'mastodon,bluesky,email', 'help' => 'Any of mastodon, bluesky, linkedin, email, separated by commas.'],
            ['key' => 'share_label', 'kind' => 'post', 'in_body' => true, 'label' => 'Share links text', 'type' => 'text', 'default' => 'Share'],
            ['key' => 'post_newsletter', 'kind' => 'post', 'in_body' => true, 'label' => 'Newsletter sign-up form', 'type' => 'checkbox', 'default' => false, 'help' => 'A Buttondown form at the end of each post. Set the newsletter name in Plugins, CMS settings.'],
            ['key' => 'newsletter_heading', 'kind' => 'post', 'in_body' => true, 'label' => 'Newsletter heading', 'type' => 'text', 'default' => 'Get new posts by email'],
            ['key' => 'post_mentions', 'kind' => 'post', 'in_body' => true, 'label' => 'Show webmentions', 'type' => 'checkbox', 'default' => false, 'help' => 'Likes, replies and mentions from other sites, collected by webmention.io (token in Plugins, CMS settings).'],
            ['key' => 'mentions_heading', 'kind' => 'post', 'in_body' => true, 'label' => 'Webmentions heading', 'type' => 'text', 'default' => 'Mentions'],
            ['key' => 'post_comments', 'kind' => 'post', 'in_body' => true, 'label' => 'Comments', 'type' => 'checkbox', 'default' => false, 'help' => 'Approved comments are written into the page. The form needs Sneeze to be running to take new comments.'],
            ['key' => 'comments_heading', 'kind' => 'post', 'in_body' => true, 'label' => 'Comments heading', 'type' => 'text', 'default' => 'Comments'],

            ['key' => 'list_heading', 'kind' => 'posts', 'label' => 'Heading', 'type' => 'text', 'default' => 'Posts'],
            ['key' => 'list_intro', 'kind' => 'posts', 'label' => 'Intro text', 'type' => 'textarea', 'default' => '', 'help' => 'Shown under the heading. Leave empty to hide it.'],
            ['key' => 'list_layout', 'kind' => 'posts', 'label' => 'Layout', 'type' => 'select', 'default' => 'list', 'choices' => [
                ['value' => 'list', 'label' => 'List'],
                ['value' => 'grid', 'label' => 'Grid'],
                ['value' => 'cards', 'label' => 'Cards'],
            ]],
            ['key' => 'list_show_image', 'kind' => 'posts', 'label' => 'Show featured images', 'type' => 'checkbox', 'default' => true],
            ['key' => 'list_show_date', 'kind' => 'posts', 'label' => 'Show dates', 'type' => 'checkbox', 'default' => true],
            ['key' => 'list_show_reading_time', 'kind' => 'posts', 'label' => 'Show reading time', 'type' => 'checkbox', 'default' => false],
            ['key' => 'list_show_author', 'kind' => 'posts', 'label' => 'Show authors', 'type' => 'checkbox', 'default' => false],
            ['key' => 'list_show_excerpt', 'kind' => 'posts', 'label' => 'Show excerpts', 'type' => 'checkbox', 'default' => true],
            ['key' => 'list_pinned_label', 'kind' => 'posts', 'label' => 'Pinned label', 'type' => 'text', 'default' => 'Pinned', 'help' => 'Shown on pinned posts, which come first. Leave empty to hide the label.'],
            ['key' => 'list_show_search', 'kind' => 'posts', 'label' => 'Show a search box', 'type' => 'checkbox', 'default' => true, 'help' => 'Searches titles, excerpts, tags, and post text in the visitor’s browser.'],
            ['key' => 'list_search_label', 'kind' => 'posts', 'label' => 'Search box text', 'type' => 'text', 'default' => 'Search posts'],
            ['key' => 'list_page_size', 'kind' => 'posts', 'label' => 'Posts before “Show more”', 'type' => 'number', 'default' => 10, 'min' => 0, 'max' => 200, 'help' => '0 shows every post at once.'],
            ['key' => 'list_more_label', 'kind' => 'posts', 'label' => 'Show more button text', 'type' => 'text', 'default' => 'Show more'],
            ['key' => 'list_empty_label', 'kind' => 'posts', 'label' => 'Text when nothing is found', 'type' => 'text', 'default' => 'No posts found.'],
            ['key' => 'taxonomy_pages', 'kind' => 'posts', 'label' => 'A page and feed for each tag and category', 'type' => 'checkbox', 'default' => true, 'help' => 'Written to posts/tag/… and posts/category/…. Tags on post pages link to them.'],
            ['key' => 'podcast_enabled', 'kind' => 'posts', 'in_body' => true, 'label' => 'Podcast feed (podcast.xml)', 'type' => 'checkbox', 'default' => false, 'help' => 'Posts with an audio file become episodes in an iTunes-ready feed.'],
            ['key' => 'podcast_title', 'kind' => 'posts', 'in_body' => true, 'label' => 'Podcast title', 'type' => 'text', 'default' => ''],
            ['key' => 'podcast_description', 'kind' => 'posts', 'in_body' => true, 'label' => 'Podcast description', 'type' => 'textarea', 'default' => ''],
            ['key' => 'podcast_author', 'kind' => 'posts', 'in_body' => true, 'label' => 'Podcast author', 'type' => 'text', 'default' => ''],
            ['key' => 'podcast_email', 'kind' => 'posts', 'in_body' => true, 'label' => 'Podcast contact email', 'type' => 'text', 'default' => ''],
            ['key' => 'podcast_image', 'kind' => 'posts', 'in_body' => true, 'label' => 'Podcast cover image', 'type' => 'text', 'default' => '', 'help' => 'A square image, at least 1400 pixels, from the media library (uploads/…).'],
            ['key' => 'podcast_category', 'kind' => 'posts', 'in_body' => true, 'label' => 'Podcast category', 'type' => 'text', 'default' => 'Technology'],
            ['key' => 'plausible', 'kind' => 'both', 'in_body' => true, 'label' => 'Plausible analytics script', 'type' => 'checkbox', 'default' => false, 'help' => 'Adds the Plausible script to every page. Set the server and site in Plugins, CMS settings.'],
            ['key' => 'author_pages', 'kind' => 'posts', 'label' => 'A page and feed for each author', 'type' => 'checkbox', 'default' => false, 'help' => 'Written to posts/author/…. Authors and co-authors link to them. Needs the tag and category pages option.'],
            ['key' => 'author_heading', 'kind' => 'posts', 'label' => 'Author page heading', 'type' => 'text', 'default' => 'Posts by {name}', 'help' => '{name} is replaced with the author.'],
            ['key' => 'tag_heading', 'kind' => 'posts', 'label' => 'Tag page heading', 'type' => 'text', 'default' => 'Posts tagged “{name}”', 'help' => '{name} is replaced with the tag.'],
            ['key' => 'category_heading', 'kind' => 'posts', 'label' => 'Category page heading', 'type' => 'text', 'default' => '{name}', 'help' => '{name} is replaced with the category.'],

            ['key' => 'date_format', 'kind' => 'both', 'label' => 'Date format', 'type' => 'select', 'default' => 'long', 'choices' => [
                ['value' => 'long', 'label' => '30 November 2026'],
                ['value' => 'us', 'label' => 'November 30, 2026'],
                ['value' => 'nb', 'label' => '30. november 2026'],
                ['value' => 'numeric', 'label' => '30.11.2026'],
                ['value' => 'iso', 'label' => '2026-11-30'],
            ]],
            ['key' => 'date_show_time', 'kind' => 'both', 'label' => 'Show the time with the date', 'type' => 'checkbox', 'default' => false],
            ['key' => 'reading_time_label', 'kind' => 'both', 'label' => 'Reading time text', 'type' => 'text', 'default' => '{n} min read', 'help' => '{n} is replaced with the minutes.'],
        ];
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        $out = [];
        foreach (self::schema() as $option) {
            $out[$option['key']] = $option['default'];
        }
        return $out;
    }

    /**
     * Known keys only, each coerced to its type. Unknown or invalid values fall back to the default.
     *
     * @return array<string, mixed>
     */
    public static function clean(mixed $input): array
    {
        $input = is_array($input) ? $input : [];
        $out = [];
        foreach (self::schema() as $option) {
            $key = $option['key'];
            $value = $input[$key] ?? $option['default'];
            switch ($option['type']) {
                case 'checkbox':
                    $out[$key] = is_bool($value) ? $value : in_array($value, [1, '1', 'true', 'on'], true);
                    break;
                case 'select':
                    $allowed = array_column($option['choices'] ?? [], 'value');
                    $out[$key] = is_string($value) && in_array($value, $allowed, true) ? $value : $option['default'];
                    break;
                case 'number':
                    $out[$key] = is_numeric($value)
                        ? max((int) ($option['min'] ?? 0), min((int) ($option['max'] ?? PHP_INT_MAX), (int) $value))
                        : $option['default'];
                    break;
                default:
                    $out[$key] = is_scalar($value) ? mb_substr(trim((string) $value), 0, 500) : $option['default'];
            }
        }
        return $out;
    }

    private const MONTHS = [
        'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
        'nb' => ['januar', 'februar', 'mars', 'april', 'mai', 'juni', 'juli', 'august', 'september', 'oktober', 'november', 'desember'],
    ];

    /** A stored date ("2026-11-30 14:05:00") written the way the date_format option says. */
    public static function formatDate(string $value, string $format, bool $withTime = false): string
    {
        $value = trim($value);
        $stamp = $value === '' ? false : strtotime($value);
        if ($stamp === false) {
            return $value;
        }
        $day = (int) date('j', $stamp);
        $month = (int) date('n', $stamp) - 1;
        $year = date('Y', $stamp);
        $time = date('H:i', $stamp);
        switch ($format) {
            case 'us':
                return self::MONTHS['en'][$month] . ' ' . $day . ', ' . $year . ($withTime ? ' at ' . date('g:i A', $stamp) : '');
            case 'nb':
                return $day . '. ' . self::MONTHS['nb'][$month] . ' ' . $year . ($withTime ? ' kl. ' . $time : '');
            case 'numeric':
                return date('d.m.Y', $stamp) . ($withTime ? ' ' . $time : '');
            case 'iso':
                return date('Y-m-d', $stamp) . ($withTime ? ' ' . $time : '');
            default:
                return $day . ' ' . self::MONTHS['en'][$month] . ' ' . $year . ($withTime ? ', ' . $time : '');
        }
    }

    public static function readingTime(int $minutes, string $label): string
    {
        $label = $label === '' ? '{n} min read' : $label;
        return str_contains($label, '{n}') ? str_replace('{n}', (string) $minutes, $label) : $minutes . ' ' . $label;
    }

    /** The series text option with {n}, {total}, and {series} replaced. */
    public static function seriesLabel(string $pattern, int $part, int $total, string $series): string
    {
        $pattern = trim($pattern) === '' ? 'Part {n} of {total} in “{series}”' : $pattern;
        return strtr($pattern, ['{n}' => (string) $part, '{total}' => (string) $total, '{series}' => $series]);
    }

    /** A heading option with {name} replaced. */
    public static function termHeading(string $pattern, string $name): string
    {
        $pattern = trim($pattern) === '' ? '{name}' : $pattern;
        return str_contains($pattern, '{name}') ? str_replace('{name}', $name, $pattern) : $pattern . ' ' . $name;
    }

    /**
     * Fields a template can use, for the reference beside the code editor.
     *
     * @return list<array{code: string, label: string}>
     */
    public static function fields(string $kind): array
    {
        $shared = [
            ['code' => '{{site.title}}', 'label' => 'Site title'],
            ['code' => '<!-- sneeze:header -->', 'label' => 'Site header'],
            ['code' => '<!-- sneeze:footer -->', 'label' => 'Site footer'],
        ];
        if ($kind === 'post') {
            return array_merge([
                ['code' => '{{post.title}}', 'label' => 'Title'],
                ['code' => '{{{post.body}}}', 'label' => 'Body (HTML)'],
                ['code' => '{{post.excerpt}}', 'label' => 'Excerpt'],
                ['code' => '{{post.image}}', 'label' => 'Featured image URL'],
                ['code' => '<img src="{{post.image}}" alt="{{post.image_alt}}">', 'label' => 'Featured image with its alt text'],
                ['code' => '{{post.author}}', 'label' => 'Author'],
                ['code' => '{{post.author_url}}', 'label' => 'Author URL'],
                ['code' => '<time datetime="{{post.datetime}}">{{post.date}}</time>', 'label' => 'Date (in the chosen format)'],
                ['code' => '{{post.reading_time}}', 'label' => 'Reading time'],
                ['code' => '{{post.href}}', 'label' => 'This post’s URL'],
                ['code' => "{{#each post.tag_links}}<a href=\"{{href}}\">#{{name}}</a> {{/each}}", 'label' => 'Tags, linked'],
                ['code' => "{{#each post.category_links}}<a href=\"{{href}}\">{{name}}</a> {{/each}}", 'label' => 'Categories, linked'],
                ['code' => "{{#if post.older}}<a href=\"{{post.older.href}}\">{{post.older.title}}</a>{{/if}}", 'label' => 'Older post'],
                ['code' => "{{#if post.newer}}<a href=\"{{post.newer.href}}\">{{post.newer.title}}</a>{{/if}}", 'label' => 'Newer post'],
                ['code' => "{{#each post.related}}\n  <a href=\"{{href}}\">{{title}}</a>\n{{/each}}", 'label' => 'Related posts'],
                ['code' => "{{#if post.series}}{{post.series.label}}{{/if}}", 'label' => 'Series: “Part 2 of 4 in …”'],
                ['code' => "{{#each post.series.parts}}\n  {{#if is_current}}<strong>{{title}}</strong>{{/if}}{{#unless is_current}}<a href=\"{{href}}\">{{title}}</a>{{/unless}}\n{{/each}}", 'label' => 'Every part of the series'],
                ['code' => "{{#if post.series.next}}<a href=\"{{post.series.next.href}}\">{{post.series.next.title}}</a>{{/if}}", 'label' => 'Next part of the series'],
                ['code' => "{{#if post.series.previous}}<a href=\"{{post.series.previous.href}}\">{{post.series.previous.title}}</a>{{/if}}", 'label' => 'Previous part of the series'],
                ['code' => '{{cms.posts_url}}', 'label' => 'URL of posts.html'],
                ['code' => "{{#if post.image}}\n{{/if}}", 'label' => 'Only if there is an image'],
            ], $shared);
        }
        return array_merge([
            ['code' => "{{#each posts}}\n  <a href=\"{{href}}\">{{title}}</a>\n{{/each}}", 'label' => 'Loop over posts'],
            ['code' => '{{title}}', 'label' => 'Post title (in the loop)'],
            ['code' => '{{href}}', 'label' => 'Post URL (in the loop)'],
            ['code' => '{{excerpt}}', 'label' => 'Excerpt (in the loop)'],
            ['code' => '{{image}}', 'label' => 'Image URL (in the loop)'],
            ['code' => '<time datetime="{{datetime}}">{{date}}</time>', 'label' => 'Date (in the loop)'],
            ['code' => '{{reading_time}}', 'label' => 'Reading time (in the loop)'],
            ['code' => '{{author}}', 'label' => 'Author (in the loop)'],
            ['code' => "{{#if pinned}}Pinned{{/if}}", 'label' => 'Only on pinned posts (in the loop)'],
            ['code' => '{{listing.heading}}', 'label' => 'Heading (changes on tag pages)'],
            ['code' => "{{#if listing.is_term}}\n{{/if}}", 'label' => 'Only on tag and category pages'],
            ['code' => '{{listing.feed}}', 'label' => 'RSS feed of this list'],
            ['code' => '{{listing.json}}', 'label' => 'URL of posts/index.json'],
        ], $shared);
    }

    /**
     * Stand-in post for the preview when nothing is published yet.
     *
     * @return array<string, mixed>
     */
    public static function samplePost(): array
    {
        return [
            'id' => 0,
            'title' => 'A sample post',
            'slug' => 'a-sample-post',
            'file' => 'a-sample-post',
            'excerpt' => 'This is how an excerpt looks. Publish a post to preview it here instead.',
            'body_html' => '<p>This is sample text so you can see the layout. The body of a real post goes here, with <strong>bold</strong>, <em>italic</em>, and <a href="#">links</a>.</p><h2>A subheading</h2><p>Paragraphs, lists, and quotes use the site styles.</p><ul><li>One point</li><li>Another point</li></ul><blockquote><p>A quoted line.</p></blockquote>',
            'featured_image' => '',
            'author_name' => 'Your name',
            'author_url' => '',
            'categories' => ['News'],
            'tags' => ['example'],
            'status' => 'published',
            'published_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
    }

    /** @return array{html: string, css: string, js: string} */
    public static function defaultTemplate(string $kind): array
    {
        if ($kind === 'post') {
            return ['html' => self::postHtml(), 'css' => self::postCss(), 'js' => ''];
        }
        return ['html' => self::indexHtml(), 'css' => self::indexCss(), 'js' => self::indexJs()];
    }

    /**
     * Earlier default templates. A stored template that still equals one of these was never
     * edited, so it can be upgraded to the current default without losing anyone's work.
     *
     * @return list<array{html: string, css: string, js: string}>
     */
    public static function previousDefaults(string $kind): array
    {
        if ($kind === 'post') {
            return [
                ['html' => CmsPublish::postTemplateHtmlV1(), 'css' => CmsPublish::postTemplateCssV1(), 'js' => ''],
                ['html' => CmsLegacyTemplates::postHtmlV1(), 'css' => CmsLegacyTemplates::postCssV1(), 'js' => ''],
                ['html' => CmsLegacyTemplates::postHtmlV2(), 'css' => CmsLegacyTemplates::postCssV2(), 'js' => ''],
                ['html' => CmsLegacyTemplates::postHtmlV3(), 'css' => CmsLegacyTemplates::postCssV3(), 'js' => ''],
            ];
        }
        return [
            ['html' => CmsPublish::legacyIndexTemplateHtml(), 'css' => CmsPublish::indexTemplateCssV1(), 'js' => ''],
            ['html' => CmsPublish::indexTemplateHtmlV2(), 'css' => CmsPublish::indexTemplateCssV1(), 'js' => CmsPublish::indexTemplateJsV2()],
            ['html' => CmsLegacyTemplates::indexHtmlV1(), 'css' => CmsLegacyTemplates::indexCssV1(), 'js' => CmsLegacyTemplates::indexJsV1()],
            ['html' => CmsLegacyTemplates::indexHtmlV2(), 'css' => CmsLegacyTemplates::indexCssV2(), 'js' => CmsLegacyTemplates::indexJsV2()],
            ['html' => CmsLegacyTemplates::indexHtmlV3(), 'css' => CmsLegacyTemplates::indexCssV3(), 'js' => CmsLegacyTemplates::indexJsV3()],
        ];
    }

    /**
     * @param array<string, mixed> $template
     */
    public static function isPreviousDefault(string $kind, array $template): bool
    {
        $html = (string) ($template['html'] ?? '');
        $css = trim((string) ($template['css'] ?? ''));
        $js = trim((string) ($template['js'] ?? ''));
        foreach (self::previousDefaults($kind) as $old) {
            if ($html === $old['html'] && ($css === '' || $css === trim($old['css'])) && ($js === '' || $js === trim($old['js']))) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $template
     */
    public static function isDefault(string $kind, array $template): bool
    {
        $default = self::defaultTemplate($kind);
        return (string) ($template['html'] ?? '') === $default['html']
            && trim((string) ($template['css'] ?? '')) === trim($default['css'])
            && trim((string) ($template['js'] ?? '')) === trim($default['js']);
    }

    /** True when the html reads the layout options, so the Design tab settings change it. */
    public static function usesOptions(string $html): bool
    {
        return str_contains($html, 'cms.');
    }

    public static function postHtml(): string
    {
        return CmsPublish::documentShell(<<<'HTML'
    <article class="post-article post-article--{{cms.post_width}} wrap" itemscope itemtype="https://schema.org/BlogPosting">
      {{#if cms.post_show_back}}<p class="post-article__back"><a href="{{cms.posts_url}}">← {{cms.post_back_label}}</a></p>{{/if}}
      <header class="post-article__header">
        <h1 itemprop="headline">{{post.title}}</h1>
        {{#if cms.post_show_meta}}<p class="post-article__meta">{{#if post.author}}<span itemprop="author">{{#if post.author_url}}<a href="{{post.author_url}}">{{post.author}}</a>{{/if}}{{#unless post.author_url}}{{post.author}}{{/unless}}</span>{{/if}}{{#if post.date}}<time datetime="{{post.datetime}}" itemprop="datePublished">{{post.date}}</time>{{/if}}{{#if cms.post_show_reading_time}}<span>{{post.reading_time}}</span>{{/if}}</p>{{/if}}
        {{#unless cms.post_show_meta}}{{#if cms.post_show_reading_time}}<p class="post-article__meta"><span>{{post.reading_time}}</span></p>{{/if}}{{/unless}}
      </header>
      {{#if cms.post_show_image}}{{#if post.image}}<figure class="post-article__hero"><img src="{{post.image}}" alt="{{post.image_alt}}" itemprop="image"{{#if post.image_width}} width="{{post.image_width}}" height="{{post.image_height}}"{{/if}}></figure>{{/if}}{{/if}}
      {{#if cms.post_show_series}}{{#if post.series}}<nav class="post-series" aria-label="{{post.series.name}}">
        <p class="post-series__label">{{post.series.label}}</p>
        <ol class="post-series__parts">{{#each post.series.parts}}<li{{#if is_current}} class="is-current" aria-current="page"{{/if}}>{{#if is_current}}<span>{{title}}</span>{{/if}}{{#unless is_current}}<a href="{{href}}">{{title}}</a>{{/unless}}</li>{{/each}}</ol>
      </nav>{{/if}}{{/if}}
      <div class="prose post-article__body" itemprop="articleBody">{{{post.body}}}</div>
      {{#if cms.post_show_series}}{{#if post.series.has_nav}}<nav class="post-nav post-nav--series" aria-label="{{post.series.name}}">
        {{#if post.series.previous}}<a class="post-nav__link post-nav__link--older" href="{{post.series.previous.href}}"><span>{{cms.series_previous_label}}</span>{{post.series.previous.title}}</a>{{/if}}
        {{#if post.series.next}}<a class="post-nav__link post-nav__link--newer" href="{{post.series.next.href}}"><span>{{cms.series_next_label}}</span>{{post.series.next.title}}</a>{{/if}}
      </nav>{{/if}}{{/if}}
      {{#if cms.post_show_tags}}{{#if post.has_terms}}<p class="post-article__tax">{{#each post.category_links}}<a href="{{href}}" rel="category">{{name}}</a>{{/each}}{{#each post.tag_links}}<a href="{{href}}" rel="tag">#{{name}}</a>{{/each}}</p>{{/if}}{{/if}}
      {{#if cms.post_show_nav}}{{#if post.has_nav}}<nav class="post-nav" aria-label="More posts">
        {{#if post.older}}<a class="post-nav__link post-nav__link--older" href="{{post.older.href}}" rel="prev"><span>{{cms.nav_older_label}}</span>{{post.older.title}}</a>{{/if}}
        {{#if post.newer}}<a class="post-nav__link post-nav__link--newer" href="{{post.newer.href}}" rel="next"><span>{{cms.nav_newer_label}}</span>{{post.newer.title}}</a>{{/if}}
      </nav>{{/if}}{{/if}}
      {{#if cms.post_show_related}}{{#if post.related}}<aside class="post-related">
        <h2>{{cms.related_heading}}</h2>
        <ul>{{#each post.related}}<li><a href="{{href}}">{{title}}</a>{{#if date}} <time datetime="{{datetime}}">{{date}}</time>{{/if}}</li>{{/each}}</ul>
      </aside>{{/if}}{{/if}}
    </article>
HTML, '{{#if post.datetime}}<meta property="article:published_time" content="{{post.datetime}}">{{/if}}{{#if post.author}}<meta property="article:author" content="{{post.author}}">{{/if}}{{#each post.categories}}<meta property="article:section" content="{{this}}">{{/each}}{{#each post.tags}}<meta property="article:tag" content="{{this}}">{{/each}}');
    }

    public static function postCss(): string
    {
        return <<<'CSS'
.post-article { padding: 2.5rem 0 3.5rem; --post-measure: 42rem; }
.post-article--wide { --post-measure: 64rem; }
.post-article__back,
.post-article__header,
.post-article__body,
.post-article__tax,
.post-nav,
.post-series,
.post-related { max-width: var(--post-measure); margin-left: auto; margin-right: auto; }
.post-article__back { margin-bottom: 1.5rem; font-size: .92rem; }
.post-article__back a { text-decoration: none; }
.post-article__header { margin-bottom: 1.75rem; }
.post-article__meta { color: var(--color-muted); font-size: .92rem; margin: .75rem 0 0; }
.post-article__meta > * + *::before { content: "·"; margin: 0 .5em; }
.post-article__hero { margin: 0 auto 1.75rem; max-width: calc(var(--post-measure) + 16rem); border-radius: var(--radius-md); overflow: hidden; }
.post-article__hero img { width: 100%; height: auto; display: block; max-height: 36rem; object-fit: cover; }
.post-article__tax { margin-top: 2rem; color: var(--color-muted); font-size: .9rem; display: flex; flex-wrap: wrap; gap: .35rem .75rem; }
.post-article__tax a { color: inherit; }
.post-nav { display: flex; gap: 1rem; justify-content: space-between; margin-top: 2.5rem; padding-top: 1.5rem; border-top: 1px solid var(--color-border); }
.post-nav__link { display: flex; flex-direction: column; gap: .2rem; text-decoration: none; max-width: 48%; }
.post-nav__link span { color: var(--color-muted); font-size: .85rem; }
.post-nav__link--newer { margin-left: auto; text-align: right; }
.post-series { margin-bottom: 1.75rem; padding: 1rem 1.25rem; border: 1px solid var(--color-border); border-radius: var(--radius-md); }
.post-series__label { margin: 0 0 .5rem; font-weight: 600; }
.post-series__parts { margin: 0; padding-left: 1.25rem; display: grid; gap: .25rem; font-size: .95rem; }
.post-series__parts .is-current { font-weight: 600; }
.post-nav--series { border-top: 0; padding-top: 0; margin-top: 2rem; }
.post-related { margin-top: 2.5rem; }
.post-related h2 { font-size: 1.15rem; margin: 0 0 .75rem; }
.post-related ul { list-style: none; padding: 0; margin: 0; display: grid; gap: .5rem; }
.post-related time { color: var(--color-muted); font-size: .85rem; margin-left: .35rem; }
@media (max-width: 600px) {
  .post-nav { flex-direction: column; }
  .post-nav__link { max-width: none; }
  .post-nav__link--newer { margin-left: 0; text-align: left; }
}
CSS;
    }

    public static function indexHtml(): string
    {
        return CmsPublish::documentShell(<<<'HTML'
    <section class="post-list post-list--{{cms.list_layout}} wrap">
      {{#if listing.is_term}}<p class="post-list__back"><a href="{{cms.posts_url}}">← {{cms.post_back_label}}</a></p>{{/if}}
      <h1>{{listing.heading}}</h1>
      {{#if listing.is_all}}{{#if cms.list_intro}}<p class="post-list__intro">{{cms.list_intro}}</p>{{/if}}{{/if}}
      {{#if cms.list_show_search}}<form class="post-list__search" role="search" data-cms-search hidden><input type="search" name="q" placeholder="{{cms.list_search_label}}" aria-label="{{cms.list_search_label}}"></form>{{/if}}
      <div class="post-list__items" data-cms-posts="{{listing.json}}" data-cms-tag="{{listing.tag}}" data-cms-category="{{listing.category}}" data-cms-page-size="{{cms.list_page_size}}">
        {{#each posts}}
        <article class="post-list__item{{#if pinned}} is-pinned{{/if}}">
          {{#if cms.list_show_image}}{{#if image}}<a class="post-list__media" href="{{href}}"><img src="{{image}}" alt=""></a>{{/if}}{{/if}}
          <div class="post-list__text">
            {{#if pinned}}{{#if cms.list_pinned_label}}<p class="post-list__pinned">{{cms.list_pinned_label}}</p>{{/if}}{{/if}}
            <h2><a href="{{href}}">{{title}}</a></h2>
            {{#if cms.list_show_date}}{{#if date}}<p class="post-list__date"><time datetime="{{datetime}}">{{date}}</time></p>{{/if}}{{/if}}
            {{#if cms.list_show_reading_time}}<p class="post-list__reading">{{reading_time}}</p>{{/if}}
            {{#if cms.list_show_author}}{{#if author}}<p class="post-list__author">{{author}}</p>{{/if}}{{/if}}
            {{#if cms.list_show_excerpt}}{{#if excerpt}}<p class="post-list__excerpt">{{excerpt}}</p>{{/if}}{{/if}}
          </div>
        </article>
        {{/each}}
      </div>
      <p class="post-list__empty" data-cms-posts-empty{{#if posts}} hidden{{/if}}>{{cms.list_empty_label}}</p>
      {{#if cms.list_page_size}}<p class="post-list__more" data-cms-more hidden><button type="button" class="btn">{{cms.list_more_label}}</button></p>{{/if}}
      {{#if listing.feed}}<p class="post-list__feed"><a href="{{listing.feed}}" type="application/rss+xml">RSS</a></p>{{/if}}
      <template data-cms-post-item>
        <article class="post-list__item">
          {{#if cms.list_show_image}}<a class="post-list__media" data-cms-field="image"><img alt=""></a>{{/if}}
          <div class="post-list__text">
            {{#if cms.list_pinned_label}}<p class="post-list__pinned" data-cms-field="pinned">{{cms.list_pinned_label}}</p>{{/if}}
            <h2><a data-cms-field="title"></a></h2>
            {{#if cms.list_show_date}}<p class="post-list__date" data-cms-field="date"><time></time></p>{{/if}}
            {{#if cms.list_show_reading_time}}<p class="post-list__reading" data-cms-field="reading_time"></p>{{/if}}
            {{#if cms.list_show_author}}<p class="post-list__author" data-cms-field="author"></p>{{/if}}
            {{#if cms.list_show_excerpt}}<p class="post-list__excerpt" data-cms-field="excerpt"></p>{{/if}}
          </div>
        </article>
      </template>
    </section>
HTML, '{{#if listing.is_term}}<link rel="alternate" type="application/rss+xml" title="{{listing.heading}}" href="{{listing.feed}}">{{/if}}');
    }

    public static function indexCss(): string
    {
        return <<<'CSS'
.post-list { padding: 2.5rem 0 3.5rem; }
.post-list__back { margin-bottom: 1rem; font-size: .92rem; }
.post-list__back a { text-decoration: none; }
.post-list__intro { color: var(--color-muted); max-width: 42rem; margin: -.25rem 0 1.5rem; }
.post-list__search { margin: 0 0 1.5rem; max-width: 26rem; }
.post-list__search input { width: 100%; padding: .6rem .8rem; font: inherit; border: 1px solid var(--color-border); border-radius: var(--radius-md); background: transparent; color: inherit; }
.post-list__items { display: grid; gap: 0; }
.post-list__item h2 { margin: 0 0 .35rem; font-size: 1.35rem; }
.post-list__item p { margin: 0 0 .25rem; color: var(--color-muted); }
.post-list__media { display: block; }
.post-list__media img { display: block; width: 100%; border-radius: var(--radius-md); object-fit: cover; }
.post-list__item .post-list__pinned { margin: 0 0 .3rem; font-size: .75rem; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: var(--color-accent, inherit); }
.post-list__empty { color: var(--color-muted); }
.post-list__more { margin: 1.75rem 0 0; text-align: center; }
.post-list__feed { margin: 1.75rem 0 0; font-size: .85rem; }

.post-list--list .post-list__item { display: flex; gap: 1.25rem; align-items: flex-start; padding: 1.25rem 0; border-bottom: 1px solid var(--color-border); }
.post-list--list .post-list__media { flex: 0 0 min(11rem, 32%); }
.post-list--list .post-list__media img { aspect-ratio: 4 / 3; }
.post-list--list .post-list__text { flex: 1; min-width: 0; }

.post-list--grid .post-list__items,
.post-list--cards .post-list__items { grid-template-columns: repeat(auto-fill, minmax(16rem, 1fr)); gap: 1.75rem; }
.post-list--grid .post-list__media,
.post-list--cards .post-list__media { margin-bottom: .85rem; }
.post-list--grid .post-list__media img,
.post-list--cards .post-list__media img { aspect-ratio: 16 / 10; }

.post-list--cards .post-list__item { border: 1px solid var(--color-border); border-radius: var(--radius-md); overflow: hidden; background: var(--color-surface, transparent); }
.post-list--cards .post-list__media { margin: 0; }
.post-list--cards .post-list__media img { border-radius: 0; }
.post-list--cards .post-list__text { padding: 1rem 1.1rem 1.2rem; }

@media (max-width: 600px) {
  .post-list--list .post-list__item { flex-direction: column; }
  .post-list--list .post-list__media { flex-basis: auto; width: 100%; }
}
CSS;
    }

    /**
     * Template script for posts.html and the tag and category pages. Plain browser JS with no
     * host calls, so it keeps working when the sneeze/ folder is removed. It loads
     * posts/index.json, filters by the page's tag or category (or ?tag= and ?category=),
     * searches with the search box (or ?q=), and shows the list a page at a time.
     */
    public static function indexJs(): string
    {
        return <<<'JS'
(function () {
  var list = document.querySelector('[data-cms-posts]');
  var shape = document.querySelector('template[data-cms-post-item]');
  if (!list || !shape || !window.fetch) return;
  var url = list.getAttribute('data-cms-posts');
  if (!url) return;
  var params = new URLSearchParams(window.location.search);
  var fold = function (value) {
    var text = String(value == null ? '' : value).toLowerCase();
    return text.normalize ? text.normalize('NFD').replace(/[̀-ͯ]/g, '') : text;
  };
  var tag = fold(list.getAttribute('data-cms-tag') || params.get('tag') || '');
  var category = fold(list.getAttribute('data-cms-category') || params.get('category') || '');
  var pageSize = parseInt(list.getAttribute('data-cms-page-size') || '0', 10) || 0;
  var search = document.querySelector('[data-cms-search]');
  var input = search ? search.querySelector('input') : null;
  var more = document.querySelector('[data-cms-more]');
  var empty = document.querySelector('[data-cms-posts-empty]');
  var posts = [];
  var shown = pageSize;
  var has = function (values, wanted) {
    if (!wanted) return true;
    return (values || []).some(function (value) { return fold(value) === wanted; });
  };
  var matches = function (post, words) {
    if (!words.length) return true;
    var haystack = fold([post.title, post.excerpt, post.author, (post.tags || []).join(' '), (post.categories || []).join(' '), post.text].join(' '));
    return words.every(function (word) { return haystack.indexOf(word) !== -1; });
  };
  var field = function (root, name) { return root.querySelector('[data-cms-field="' + name + '"]'); };
  var text = function (root, name, value) {
    var el = field(root, name);
    if (!el) return;
    if (value) el.textContent = value;
    else el.remove();
  };
  var build = function (post) {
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
        // Focal point and crops from the media library, as Sneeze renders them on the server.
        if (post.image_style) img.setAttribute('style', post.image_style);
        if (post.image_srcset) {
          img.setAttribute('srcset', post.image_srcset);
          if (post.image_sizes) img.setAttribute('sizes', post.image_sizes);
        }
        if (post.image_sources && post.image_sources.length && img.parentNode) {
          var picture = document.createElement('picture');
          post.image_sources.forEach(function (source) {
            var el = document.createElement('source');
            if (source.media) el.setAttribute('media', source.media);
            if (source.type) el.setAttribute('type', source.type);
            el.setAttribute('srcset', source.srcset || '');
            picture.appendChild(el);
          });
          img.parentNode.replaceChild(picture, img);
          picture.appendChild(img);
        }
        if (image.tagName === 'A') image.href = post.href || '#';
      } else {
        image.remove();
      }
    }
    var date = field(item, 'date');
    if (date) {
      var time = date.tagName === 'TIME' ? date : date.querySelector('time');
      if ((post.date || post.published_at) && time) {
        time.textContent = post.date || post.published_at;
        time.setAttribute('datetime', post.datetime || post.published_at);
      } else {
        date.remove();
      }
    }
    text(item, 'reading_time', post.reading_time);
    text(item, 'author', post.author);
    text(item, 'excerpt', post.excerpt);
    var pinned = field(item, 'pinned');
    if (pinned && !post.pinned) pinned.remove();
    if (post.pinned) item.classList.add('is-pinned');
    return item;
  };
  var render = function () {
    var words = fold(input ? input.value : '').split(/\s+/).filter(Boolean);
    var found = posts.filter(function (post) {
      return has(post.tags, tag) && has(post.categories, category) && matches(post, words);
    });
    var visible = pageSize ? found.slice(0, shown) : found;
    var fragment = document.createDocumentFragment();
    visible.forEach(function (post) { fragment.appendChild(build(post)); });
    list.replaceChildren(fragment);
    if (empty) empty.hidden = found.length > 0;
    if (more) more.hidden = visible.length >= found.length;
  };
  fetch(url, { cache: 'no-cache' }).then(function (response) {
    if (!response.ok) throw new Error('HTTP ' + response.status);
    return response.json();
  }).then(function (data) {
    posts = (data && data.posts) || [];
    if (search && input) {
      search.hidden = false;
      input.value = params.get('q') || '';
      search.addEventListener('submit', function (event) { event.preventDefault(); });
      input.addEventListener('input', function () { shown = pageSize; render(); });
    }
    if (more) {
      var button = more.querySelector('button') || more;
      button.addEventListener('click', function () { shown += pageSize; render(); });
    }
    render();
  }).catch(function () {
    // Keep the list that was rendered at publish time.
  });
})();
JS;
    }
}
