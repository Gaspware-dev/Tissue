<?php

declare(strict_types=1);

/**
 * Block types for Sneeze's block editor: the posts list (query loop), latest posts, pagination,
 * post fields, previous/next, taxonomy lists, archives, and the table of contents. Their data
 * comes from CmsBlocks at compile time. The published HTML is plain and static.
 */
final class CmsTissueBlockDefs
{
    private const YES_NO = ['Yes', 'No'];

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        return [
            self::postsList(),
            self::latest(),
            self::pagination(),
            self::postField(),
            self::postNav(),
            self::categories(),
            self::terms(),
            self::tagCloud(),
            self::archives(),
            self::title(),
            self::toc(),
        ];
    }

    /** Shown in the editor when the block prints nothing (it needs the page around it). */
    private const HINTS = [
        'tissue-pagination' => 'Pagination: links show here once a Posts list on this page is set to "Split into pages" and has more than one page of posts.',
        'tissue-post-field' => 'Post field: shows the chosen field of the post when this is placed in the Post template. Nothing to show on an ordinary page.',
        'tissue-post-nav' => 'Previous / next post: shows links to the neighbouring posts when placed in the Post template.',
        'tissue-toc' => 'Table of contents: lists the headings of the post when placed in the Post template and the post has enough headings.',
    ];

    private static function def(string $name, string $slug, string $icon, array $fields, string $html, string $css, array $variants = []): array
    {
        $schema = ['fields' => $fields, 'slots' => []];
        if ($variants !== []) {
            $schema['variants'] = $variants;
        }
        return ['name' => $name, 'slug' => $slug, 'category' => 'tissue', 'icon' => $icon, 'schema' => $schema, 'html' => $html, 'css' => $css, 'js' => '', 'hint' => self::HINTS[$slug] ?? ''];
    }

    private static function yesNo(string $name, string $label): array
    {
        return ['name' => $name, 'label' => $label, 'type' => 'select', 'options' => self::YES_NO];
    }

    /** One list item, shared by the posts list and latest posts. */
    private const ITEM = <<<'HTML'
    {{#each posts}}
    <article class="tissue-posts__item">
      {{#if show_image}}{{#if image}}<a class="tissue-posts__media" href="{{url}}"><img src="{{image}}" alt="" loading="lazy" decoding="async"></a>{{/if}}{{/if}}
      <div class="tissue-posts__body">
        <h3 class="tissue-posts__title"><a href="{{url}}">{{title}}</a></h3>
        {{#if show_date}}{{#if date}}<time class="tissue-posts__date" datetime="{{datetime}}">{{date}}</time>{{/if}}{{/if}}
        {{#if show_author}}{{#if author}}<span class="tissue-posts__author">{{author}}</span>{{/if}}{{/if}}
        {{#if show_excerpt}}{{#if excerpt}}<p class="tissue-posts__excerpt">{{excerpt}}</p>{{/if}}{{/if}}
      </div>
    </article>
    {{/each}}
HTML;

    private const LIST_CSS = <<<'CSS'
.tissue-posts { padding: 2rem 0; }
.tissue-posts__items { display: grid; gap: 1.5rem; }
.tissue-posts__item { min-width: 0; }
.tissue-posts__media { display: block; margin-bottom: .75rem; }
.tissue-posts__media img { display: block; width: 100%; aspect-ratio: 16 / 10; object-fit: cover; border-radius: var(--radius-md); }
.tissue-posts__title { margin: 0 0 .35rem; font-size: 1.15rem; }
.tissue-posts__date, .tissue-posts__author { color: var(--color-muted); font-size: .9rem; margin-right: .6rem; }
.tissue-posts__excerpt { margin: .35rem 0 0; color: var(--color-muted); }
.tissue-posts.v-layout-list .tissue-posts__item { display: grid; grid-template-columns: minmax(0, 12rem) 1fr; gap: 1rem; align-items: start; }
.tissue-posts.v-layout-list .tissue-posts__item:not(:has(.tissue-posts__media)) { grid-template-columns: 1fr; }
.tissue-posts.v-layout-list .tissue-posts__media { margin: 0; }
.tissue-posts.v-layout-grid .tissue-posts__items { grid-template-columns: repeat(auto-fill, minmax(15rem, 1fr)); }
.tissue-posts.v-layout-cards .tissue-posts__items { grid-template-columns: repeat(auto-fill, minmax(16rem, 1fr)); }
.tissue-posts.v-layout-cards .tissue-posts__item { border: 1px solid var(--color-border); border-radius: var(--radius-md); overflow: hidden; }
.tissue-posts.v-layout-cards .tissue-posts__media { margin: 0; }
.tissue-posts.v-layout-cards .tissue-posts__media img { border-radius: 0; }
.tissue-posts.v-layout-cards .tissue-posts__body { padding: 1rem; }
.tissue-posts__empty { color: var(--color-muted); }
CSS;

    private static function postsList(): array
    {
        return self::def('Posts list', 'tissue-posts-list', '☰', [
            ['name' => 'heading', 'label' => 'Heading', 'type' => 'text'],
            ['name' => 'count', 'label' => 'Posts per page (1–50)', 'type' => 'number'],
            ['name' => 'category', 'label' => 'Only this category', 'type' => 'text'],
            ['name' => 'tag', 'label' => 'Only this tag', 'type' => 'text'],
            ['name' => 'order', 'label' => 'Order', 'type' => 'select', 'options' => ['Newest first', 'Oldest first', 'Title A–Z']],
            self::yesNo('show_image', 'Show image'),
            self::yesNo('show_excerpt', 'Show excerpt'),
            self::yesNo('show_date', 'Show date'),
            ['name' => 'show_author', 'label' => 'Show author', 'type' => 'select', 'options' => ['No', 'Yes']],
            ['name' => 'paginate', 'label' => 'Split into pages (/page/2/)', 'type' => 'select', 'options' => ['No', 'Yes']],
            ['name' => 'empty_text', 'label' => 'Text when there are no posts', 'type' => 'text'],
        ], <<<'HTML'
<section class="tissue-posts wrap {{variant_class}}">
  {{#if heading}}<h2>{{heading}}</h2>{{/if}}
  {{#if has_posts}}<div class="tissue-posts__items">
HTML . "\n" . self::ITEM . <<<'HTML'

  </div>{{/if}}
  {{#unless has_posts}}<p class="tissue-posts__empty">{{#if empty_text}}{{empty_text}}{{/if}}{{#unless empty_text}}No posts yet.{{/unless}}</p>{{/unless}}
</section>
HTML, self::LIST_CSS, [['name' => 'layout', 'label' => 'Layout', 'options' => ['list', 'grid', 'cards'], 'default' => 'list']]);
    }

    private static function latest(): array
    {
        return self::def('Latest posts (compact)', 'tissue-latest-posts', '✎', [
            ['name' => 'heading', 'label' => 'Heading', 'type' => 'text'],
            ['name' => 'count', 'label' => 'How many posts (1–50)', 'type' => 'number'],
            ['name' => 'category', 'label' => 'Only this category', 'type' => 'text'],
            ['name' => 'tag', 'label' => 'Only this tag', 'type' => 'text'],
            ['name' => 'show_date', 'label' => 'Show date', 'type' => 'select', 'options' => self::YES_NO],
        ], <<<'HTML'
<section class="tissue-latest wrap">
  {{#if heading}}<h2>{{heading}}</h2>{{/if}}
  {{#if has_posts}}<ul class="tissue-latest__list">
    {{#each posts}}<li><a href="{{url}}">{{title}}</a>{{#if show_date}}{{#if date}} <time datetime="{{datetime}}">{{date}}</time>{{/if}}{{/if}}</li>{{/each}}
  </ul>{{/if}}
  {{#unless has_posts}}<p class="tissue-posts__empty">No posts yet.</p>{{/unless}}
</section>
HTML, <<<'CSS'
.tissue-latest { padding: 1.5rem 0; }
.tissue-latest__list { list-style: none; margin: 0; padding: 0; }
.tissue-latest__list li { padding: .4rem 0; border-bottom: 1px solid var(--color-border); }
.tissue-latest__list time { color: var(--color-muted); font-size: .85rem; margin-left: .35rem; }
CSS);
    }

    private static function pagination(): array
    {
        return self::def('Pagination', 'tissue-pagination', '⇆', [
            ['name' => 'style', 'label' => 'Links', 'type' => 'select', 'options' => ['Previous and next', 'Numbered', 'Both']],
            ['name' => 'prev_label', 'label' => 'Previous label', 'type' => 'text'],
            ['name' => 'next_label', 'label' => 'Next label', 'type' => 'text'],
        ], <<<'HTML'
{{#if has_pages}}<nav class="tissue-pagination wrap" aria-label="Pages">
  {{#if show_prev_next}}{{#if has_prev}}<a class="tissue-pagination__prev" rel="prev" href="{{prev_href}}">{{prev_label}}</a>{{/if}}{{/if}}
  {{#if show_numbers}}<ul class="tissue-pagination__pages">
    {{#each links}}<li>{{#if gap}}<span aria-hidden="true">…</span>{{/if}}{{#unless gap}}{{#if is_current}}<span aria-current="page">{{n}}</span>{{/if}}{{#unless is_current}}<a href="{{href}}">{{n}}</a>{{/unless}}{{/unless}}</li>{{/each}}
  </ul>{{/if}}
  {{#if show_prev_next}}{{#if has_next}}<a class="tissue-pagination__next" rel="next" href="{{next_href}}">{{next_label}}</a>{{/if}}{{/if}}
</nav>{{/if}}
HTML, <<<'CSS'
.tissue-pagination { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 1rem; padding: 1.5rem 0; }
.tissue-pagination__pages { display: flex; gap: .4rem; list-style: none; margin: 0; padding: 0; }
.tissue-pagination__pages a, .tissue-pagination__pages span { display: inline-block; min-width: 2rem; padding: .25rem .5rem; text-align: center; border: 1px solid var(--color-border); border-radius: var(--radius-md); text-decoration: none; }
.tissue-pagination__pages [aria-current] { font-weight: 700; border-color: currentColor; }
CSS);
    }

    private static function postField(): array
    {
        return self::def('Post field', 'tissue-post-field', '¶', [
            ['name' => 'field', 'label' => 'Field', 'type' => 'select', 'options' => ['Title', 'Excerpt', 'Featured image', 'Date', 'Modified date', 'Author name', 'Author bio', 'Categories', 'Tags', 'Time to read', 'Read more link']],
            ['name' => 'heading_level', 'label' => 'Title heading level', 'type' => 'select', 'options' => ['h1', 'h2', 'h3', 'h4']],
            ['name' => 'link_title', 'label' => 'Link the title to the post', 'type' => 'select', 'options' => ['No', 'Yes']],
            ['name' => 'label', 'label' => 'Read more text', 'type' => 'text'],
        ], <<<'HTML'
{{#if has_value}}<div class="tissue-field wrap">
  {{#if is_title}}{{#if is_h1}}<h1 class="tissue-field__title">{{#if link_title}}<a href="{{href}}">{{text}}</a>{{/if}}{{#unless link_title}}{{text}}{{/unless}}</h1>{{/if}}{{#if is_h2}}<h2 class="tissue-field__title">{{#if link_title}}<a href="{{href}}">{{text}}</a>{{/if}}{{#unless link_title}}{{text}}{{/unless}}</h2>{{/if}}{{#if is_h3}}<h3 class="tissue-field__title">{{#if link_title}}<a href="{{href}}">{{text}}</a>{{/if}}{{#unless link_title}}{{text}}{{/unless}}</h3>{{/if}}{{#if is_h4}}<h4 class="tissue-field__title">{{#if link_title}}<a href="{{href}}">{{text}}</a>{{/if}}{{#unless link_title}}{{text}}{{/unless}}</h4>{{/if}}{{/if}}
  {{#if is_excerpt}}<p class="tissue-field__excerpt">{{text}}</p>{{/if}}
  {{#if is_image}}<img class="tissue-field__image" src="{{image}}" alt="{{text}}" loading="lazy" decoding="async">{{/if}}
  {{#if is_date}}<time class="tissue-field__date" datetime="{{datetime}}">{{text}}</time>{{/if}}
  {{#if is_modified}}<span class="tissue-field__modified">Updated <time datetime="{{datetime}}">{{text}}</time></span>{{/if}}
  {{#if is_author}}<span class="tissue-field__author">{{text}}</span>{{/if}}
  {{#if is_bio}}<p class="tissue-field__bio">{{text}}</p>{{/if}}
  {{#if is_categories}}<ul class="tissue-field__terms">{{#each items}}<li>{{#if href}}<a href="{{href}}" rel="category">{{name}}</a>{{/if}}{{#unless href}}{{name}}{{/unless}}</li>{{/each}}</ul>{{/if}}
  {{#if is_tags}}<ul class="tissue-field__terms">{{#each items}}<li>{{#if href}}<a href="{{href}}" rel="tag">{{name}}</a>{{/if}}{{#unless href}}{{name}}{{/unless}}</li>{{/each}}</ul>{{/if}}
  {{#if is_time}}<span class="tissue-field__time">{{text}}</span>{{/if}}
  {{#if is_more}}<a class="tissue-field__more" href="{{href}}">{{text}}</a>{{/if}}
</div>{{/if}}
HTML, <<<'CSS'
.tissue-field { margin: .5rem 0; }
.tissue-field__image { display: block; max-width: 100%; height: auto; border-radius: var(--radius-md); }
.tissue-field__date, .tissue-field__modified, .tissue-field__author, .tissue-field__time { color: var(--color-muted); }
.tissue-field__terms { display: flex; flex-wrap: wrap; gap: .4rem; list-style: none; margin: 0; padding: 0; }
.tissue-field__terms li { padding: .15rem .6rem; border: 1px solid var(--color-border); border-radius: 999px; }
CSS);
    }

    private static function postNav(): array
    {
        return self::def('Previous / next post', 'tissue-post-nav', '↔', [
            ['name' => 'older_label', 'label' => 'Older label', 'type' => 'text'],
            ['name' => 'newer_label', 'label' => 'Newer label', 'type' => 'text'],
        ], <<<'HTML'
{{#if has_nav}}<nav class="tissue-postnav wrap" aria-label="More posts">
  {{#if has_older}}<a class="tissue-postnav__older" rel="prev" href="{{older.href}}"><span>{{older_label}}</span> {{older.title}}</a>{{/if}}
  {{#if has_newer}}<a class="tissue-postnav__newer" rel="next" href="{{newer.href}}"><span>{{newer_label}}</span> {{newer.title}}</a>{{/if}}
</nav>{{/if}}
HTML, <<<'CSS'
.tissue-postnav { display: flex; justify-content: space-between; gap: 1rem; padding: 1.5rem 0; border-top: 1px solid var(--color-border); }
.tissue-postnav a { text-decoration: none; }
.tissue-postnav span { display: block; color: var(--color-muted); font-size: .85rem; }
.tissue-postnav__newer { margin-left: auto; text-align: right; }
CSS);
    }

    private static function termHtml(string $class, string $label): string
    {
        return <<<HTML
<nav class="{$class} wrap" aria-label="{$label}">
  {{#if heading}}<h2>{{heading}}</h2>{{/if}}
  {{#if has_terms}}<ul class="{$class}__list">
    {{#each terms}}<li class="{{class}}">{{#if has_href}}<a href="{{href}}">{{name}}</a>{{/if}}{{#unless has_href}}{{name}}{{/unless}}{{#if show_counts}} <span class="{$class}__count">{{count}}</span>{{/if}}</li>{{/each}}
  </ul>{{/if}}
</nav>
HTML;
    }

    private const TERM_CSS = <<<'CSS'
.tissue-terms { padding: 1.5rem 0; }
.tissue-terms__list { list-style: none; padding: 0; margin: 0; }
.tissue-terms.v-style-pills .tissue-terms__list { display: flex; flex-wrap: wrap; gap: .5rem; }
.tissue-terms.v-style-pills .tissue-terms__list a { display: inline-block; padding: .25rem .7rem; border: 1px solid var(--color-border); border-radius: 999px; text-decoration: none; }
.tissue-terms__count { color: var(--color-muted); font-size: .85em; }
CSS;

    private static function categories(): array
    {
        return self::def('Categories list', 'tissue-categories', '▦', [
            ['name' => 'heading', 'label' => 'Heading', 'type' => 'text'],
            self::yesNo('counts', 'Show post counts'),
            ['name' => 'limit', 'label' => 'Most categories to show', 'type' => 'number'],
        ], self::termHtml('tissue-terms', 'Categories'), self::TERM_CSS, [['name' => 'style', 'label' => 'Style', 'options' => ['list', 'pills'], 'default' => 'list']]);
    }

    private static function terms(): array
    {
        return self::def('Terms list', 'tissue-terms', '#', [
            ['name' => 'heading', 'label' => 'Heading', 'type' => 'text'],
            ['name' => 'kind', 'label' => 'List', 'type' => 'select', 'options' => ['Tags', 'Categories', 'Authors']],
            self::yesNo('counts', 'Show post counts'),
            ['name' => 'limit', 'label' => 'Most terms to show', 'type' => 'number'],
        ], self::termHtml('tissue-terms', 'Terms'), self::TERM_CSS, [['name' => 'style', 'label' => 'Style', 'options' => ['pills', 'list'], 'default' => 'pills']]);
    }

    private static function tagCloud(): array
    {
        return self::def('Tag cloud', 'tissue-tag-cloud', '☁', [
            ['name' => 'heading', 'label' => 'Heading', 'type' => 'text'],
            ['name' => 'kind', 'label' => 'Cloud of', 'type' => 'select', 'options' => ['Tags', 'Categories']],
            ['name' => 'counts', 'label' => 'Show post counts', 'type' => 'select', 'options' => ['No', 'Yes']],
            ['name' => 'limit', 'label' => 'Most terms to show', 'type' => 'number'],
        ], <<<'HTML'
<nav class="tissue-cloud wrap" aria-label="Tag cloud">
  {{#if heading}}<h2>{{heading}}</h2>{{/if}}
  {{#if has_terms}}<ul class="tissue-cloud__list">
    {{#each terms}}<li class="{{class}}">{{#if has_href}}<a href="{{href}}">{{name}}</a>{{/if}}{{#unless has_href}}{{name}}{{/unless}}{{#if show_counts}} <span class="tissue-cloud__count">{{count}}</span>{{/if}}</li>{{/each}}
  </ul>{{/if}}
</nav>
HTML, <<<'CSS'
.tissue-cloud { padding: 1.5rem 0; }
.tissue-cloud__list { display: flex; flex-wrap: wrap; align-items: baseline; gap: .4rem .9rem; list-style: none; margin: 0; padding: 0; }
.tissue-cloud-1 { font-size: .85rem; } .tissue-cloud-2 { font-size: 1rem; } .tissue-cloud-3 { font-size: 1.2rem; }
.tissue-cloud-4 { font-size: 1.5rem; } .tissue-cloud-5 { font-size: 1.9rem; font-weight: 600; }
.tissue-cloud__count { color: var(--color-muted); font-size: .7em; }
CSS);
    }

    private static function archives(): array
    {
        return self::def('Archives', 'tissue-archives', '▤', [
            ['name' => 'heading', 'label' => 'Heading', 'type' => 'text'],
            ['name' => 'group', 'label' => 'Group by', 'type' => 'select', 'options' => ['Month', 'Year']],
            ['name' => 'list_posts', 'label' => 'List the posts', 'type' => 'select', 'options' => ['No', 'Yes']],
            self::yesNo('counts', 'Show post counts'),
        ], <<<'HTML'
<section class="tissue-archives wrap">
  {{#if heading}}<h2>{{heading}}</h2>{{/if}}
  {{#if has_groups}}<ul class="tissue-archives__list">
    {{#each groups}}<li>{{label}}{{#if show_counts}} <span class="tissue-archives__count">{{count}}</span>{{/if}}
      {{#if show_posts}}<ul>{{#each posts}}<li><a href="{{href}}">{{title}}</a></li>{{/each}}</ul>{{/if}}
    </li>{{/each}}
  </ul>{{/if}}
</section>
HTML, <<<'CSS'
.tissue-archives { padding: 1.5rem 0; }
.tissue-archives__list, .tissue-archives__list ul { list-style: none; margin: 0; padding: 0; }
.tissue-archives__list > li { padding: .4rem 0; border-bottom: 1px solid var(--color-border); font-weight: 600; }
.tissue-archives__list ul { margin-top: .35rem; padding-left: 1rem; font-weight: 400; }
.tissue-archives__count { color: var(--color-muted); font-weight: 400; font-size: .85em; }
CSS);
    }

    private static function title(): array
    {
        return self::def('Archive / query title', 'tissue-archive-title', 'H', [
            ['name' => 'title_kind', 'label' => 'Title', 'type' => 'select', 'options' => ['Archive title', 'Query title']],
            ['name' => 'level', 'label' => 'Heading level', 'type' => 'select', 'options' => ['h1', 'h2', 'h3']],
            ['name' => 'kind', 'label' => 'Term kind (when not on a term page)', 'type' => 'select', 'options' => ['Tag', 'Category', 'Author']],
            ['name' => 'term', 'label' => 'Term name (when not on a term page)', 'type' => 'text'],
            ['name' => 'fallback', 'label' => 'Title with no term', 'type' => 'text'],
        ], <<<'HTML'
<header class="tissue-title wrap">{{#if is_h1}}<h1>{{text}}</h1>{{/if}}{{#if is_h2}}<h2>{{text}}</h2>{{/if}}{{#if is_h3}}<h3>{{text}}</h3>{{/if}}</header>
HTML, '.tissue-title { padding: 1.5rem 0 .5rem; } .tissue-title > * { margin: 0; }');
    }

    private static function toc(): array
    {
        return self::def('Table of contents', 'tissue-toc', '≡', [
            ['name' => 'label', 'label' => 'Heading', 'type' => 'text'],
            ['name' => 'min', 'label' => 'Headings needed to show it', 'type' => 'number'],
        ], <<<'HTML'
{{#if has_items}}<nav class="tissue-toc wrap" aria-label="{{label}}">
  <p class="tissue-toc__title">{{label}}</p>
  <ol class="tissue-toc__list">
    {{#each items}}<li class="{{indent}}"><a href="{{href}}">{{text}}</a></li>{{/each}}
  </ol>
</nav>{{/if}}
HTML, <<<'CSS'
.tissue-toc { margin: 0 0 2rem; padding: 1rem 1.25rem; border: 1px solid var(--color-border); border-radius: var(--radius-md); }
.tissue-toc__title { margin: 0 0 .5rem; font-weight: 600; }
.tissue-toc__list { margin: 0; padding-left: 1.25rem; }
.tissue-toc-l3 { margin-left: 1rem; } .tissue-toc-l4 { margin-left: 2rem; }
CSS);
    }
}
