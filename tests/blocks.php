<?php

declare(strict_types=1);

// tissue-* blocks: data from CmsBlocks, rendered through a small Sneeze-template stand-in
// ({{x}} escaped, {{{x}}} raw, #if, #unless, #each, dotted names, parent lookups).
// Included by tests/run.php, which provides check() and checkSame().

function tplLookup(array $stack, string $path): mixed
{
    $parts = explode('.', $path);
    foreach (array_reverse($stack) as $ctx) {
        if (is_array($ctx) && array_key_exists($parts[0], $ctx)) {
            $v = $ctx;
            foreach ($parts as $p) {
                if (!is_array($v) || !array_key_exists($p, $v)) {
                    return null;
                }
                $v = $v[$p];
            }
            return $v;
        }
    }
    return null;
}

function tplRender(string $t, array $stack): string
{
    $out = '';
    $pos = 0;
    while (preg_match('/\{\{(#if|#unless|#each)\s+([\w.]+)\}\}|\{\{\{([\w.]+)\}\}\}|\{\{([\w.]+)\}\}/', $t, $m, PREG_OFFSET_CAPTURE, $pos)) {
        $out .= substr($t, $pos, $m[0][1] - $pos);
        $pos = $m[0][1] + strlen($m[0][0]);
        if (($m[1][0] ?? '') !== '') {
            $depth = 1;
            $scan = $pos;
            $end = $pos;
            while ($depth > 0 && preg_match('/\{\{#\w+\s+[\w.]+\}\}|\{\{\/\w+\}\}/', $t, $n, PREG_OFFSET_CAPTURE, $scan)) {
                $depth += str_starts_with($n[0][0], '{{#') ? 1 : -1;
                $end = $n[0][1];
                $scan = $n[0][1] + strlen($n[0][0]);
            }
            $inner = substr($t, $pos, $end - $pos);
            $pos = $scan;
            $val = tplLookup($stack, $m[2][0]);
            $truthy = !($val === null || $val === '' || $val === false || $val === 0 || $val === [] || $val === '0');
            if ($m[1][0] === '#if' && $truthy || $m[1][0] === '#unless' && !$truthy) {
                $out .= tplRender($inner, $stack);
            } elseif ($m[1][0] === '#each' && is_array($val)) {
                foreach ($val as $item) {
                    $out .= tplRender($inner, [...$stack, is_array($item) ? $item : ['this' => $item]]);
                }
            }
        } elseif (($m[3][0] ?? '') !== '') {
            $v = tplLookup($stack, $m[3][0]);
            $out .= is_scalar($v) ? (string) $v : '';
        } else {
            $v = tplLookup($stack, $m[4][0]);
            $out .= is_scalar($v) ? htmlspecialchars((string) $v, ENT_QUOTES) : '';
        }
    }
    return $out . substr($t, $pos);
}

/** @param array<string, mixed> $data @param array<string, mixed> $ctx */
function renderTissue(string $slug, array $data, array $rows, array $ctx = [], string $variant = ''): string
{
    $kind = CmsBlocks::kind($slug);
    $def = null;
    foreach (CmsTissueBlockDefs::all() as $d) {
        if ($d['slug'] === $slug) {
            $def = $d;
        }
    }
    $href = static fn (string $k, string $n): string => '/posts/' . $k . '/' . strtolower($n) . '.html';
    $out = CmsBlocks::data((string) $kind, $data, $rows, $href, '/posts.html', $ctx);
    $out['variant_class'] = $variant;
    return tplRender((string) $def['html'], [$out]);
}

$posts = [];
foreach (range(1, 7) as $i) {
    $posts[] = [
        'title' => 'Post ' . $i, 'href' => '/p' . $i . '.html', 'excerpt' => 'Excerpt ' . $i, 'image' => '/img/' . $i . '.jpg',
        'published_at' => sprintf('2026-%02d-10 09:00:00', 8 - $i), 'date' => 'Date ' . $i, 'datetime' => '2026-0' . (8 - $i) . '-10',
        'author' => 'Ann', 'categories' => $i % 2 ? ['News'] : ['Notes'], 'tags' => $i % 3 === 0 ? ['php', 'cms'] : ['php'],
    ];
}
$posts[0]['title'] = '<script>alert(1)</script> & "q"';

// 1. Posts list
$html = renderTissue('tissue-posts-list', ['count' => 3], $posts, [], 'v-layout-grid');
check(substr_count($html, 'tissue-posts__item"') === 3, 'posts list: count');
check(str_contains($html, 'v-layout-grid') && str_contains($html, 'href="/p2.html"') && str_contains($html, 'src="/img/2.jpg"') && str_contains($html, 'Excerpt 2'), 'posts list: url, image, excerpt, variant class');
check(!str_contains($html, '<script>') && str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;q&quot;'), 'posts list: titles are escaped');
check(!str_contains($html, 'Ann'), 'posts list: author hidden by default');
$html = renderTissue('tissue-posts-list', ['count' => 2, 'show_image' => 'No', 'show_excerpt' => 'No', 'show_date' => 'No', 'show_author' => 'Yes'], $posts);
check(!str_contains($html, '<img') && !str_contains($html, 'Excerpt') && !str_contains($html, 'Date ') && str_contains($html, 'Ann'), 'posts list: show flags');
$many = [];
foreach (range(1, 80) as $i) {
    $many[] = ['title' => 'M' . $i, 'href' => '/m' . $i, 'published_at' => '2026-01-01 00:00:00', 'tags' => [], 'categories' => []];
}
checkSame(count(CmsBlocks::data(CmsBlocks::POSTS_LIST, ['count' => 999], $many, fn () => '', '/p')['posts']), 50, 'posts list: count capped at 50');
checkSame(count(CmsBlocks::data(CmsBlocks::POSTS_LIST, ['count' => -4], $many, fn () => '', '/p')['posts']), 6, 'posts list: bad count falls back');
$html = renderTissue('tissue-posts-list', ['category' => 'notes', 'count' => 50], $posts);
check(substr_count($html, 'tissue-posts__item"') === 3 && !str_contains($html, 'Post 1<'), 'posts list: category filter (case-insensitive)');
$html = renderTissue('tissue-posts-list', ['tag' => 'CMS', 'count' => 50], $posts);
check(substr_count($html, 'tissue-posts__item"') === 2, 'posts list: tag filter');
$html = renderTissue('tissue-posts-list', ['order' => 'Oldest first', 'count' => 1], $posts);
check(str_contains($html, 'Post 7'), 'posts list: oldest first');
$html = renderTissue('tissue-posts-list', ['order' => 'Title A–Z', 'count' => 1], $posts);
check(str_contains($html, '&lt;script&gt;'), 'posts list: title order');
check(str_contains(renderTissue('tissue-posts-list', ['category' => 'zzz'], $posts), 'No posts yet.'), 'posts list: empty text');
check(str_contains(renderTissue('tissue-posts-list', ['category' => 'zzz', 'empty_text' => 'Nothing <b>here</b>'], $posts), 'Nothing &lt;b&gt;here&lt;/b&gt;'), 'posts list: empty text escaped');
$cats = CmsBlocks::data(CmsBlocks::POSTS_LIST, ['count' => 1, 'order' => 'Oldest first'], $posts, fn (string $k, string $n) => "/$k/$n", '/p')['posts'][0];
check($cats['url'] === '/p7.html' && $cats['category_links'][0] === ['name' => 'News', 'href' => '/category/News'] && $cats['category_text'] === 'News', 'posts list: item has url and category links');

// 2. Latest posts
$html = renderTissue('tissue-latest-posts', [], $posts);
check(substr_count($html, '<li>') === 5 && !str_contains($html, '<img') && !str_contains($html, 'Excerpt'), 'latest posts: five, compact');
check(substr_count(renderTissue('tissue-latest-posts', ['count' => 2], $posts), '<li>') === 2, 'latest posts: count');

// 3. Pagination
$list = ['count' => 3, 'paginate' => 'Yes'];
$href = static fn (int $n): string => $n === 1 ? '/blog.html' : '/blog/page/' . $n . '/';
checkSame(CmsBlocks::pageCount($list, $posts), 3, 'pagination: 7 posts at 3 a page is 3 pages');
$html = renderTissue('tissue-posts-list', $list + ['count' => 3], $posts, ['page' => 2]);
check(str_contains($html, 'Post 4') && str_contains($html, 'Post 6') && !str_contains($html, 'Post 3') && !str_contains($html, 'Post 7'), 'pagination: page 2 shows its slice');
check(str_contains(renderTissue('tissue-posts-list', $list, $posts, ['page' => 99]), 'Post 7'), 'pagination: page past the end shows the last');
check(str_contains(renderTissue('tissue-posts-list', ['count' => 3], $posts, ['page' => 2]), 'Post 1<') === false && substr_count(renderTissue('tissue-posts-list', ['count' => 3], $posts, ['page' => 2]), 'tissue-posts__item"') === 3, 'pagination: off means one page');
$html = renderTissue('tissue-pagination', [], $posts, ['list' => $list, 'page' => 2, 'page_href' => $href]);
check(str_contains($html, 'rel="prev" href="/blog.html"') && str_contains($html, 'rel="next" href="/blog/page/3/"'), 'pagination: previous and next links');
check(str_contains($html, '<span aria-current="page">2</span>') && str_contains($html, '<a href="/blog/page/3/">3</a>') && str_contains($html, '<a href="/blog.html">1</a>'), 'pagination: numbered links');
$html = renderTissue('tissue-pagination', [], $posts, ['list' => $list, 'page' => 1, 'page_href' => $href]);
check(!str_contains($html, 'rel="prev"') && str_contains($html, 'rel="next"'), 'pagination: no previous on page 1');
check(!str_contains(renderTissue('tissue-pagination', ['style' => 'Numbered'], $posts, ['list' => $list, 'page' => 2, 'page_href' => $href]), 'rel="next"'), 'pagination: numbered only');
check(!str_contains(renderTissue('tissue-pagination', ['style' => 'Previous and next'], $posts, ['list' => $list, 'page' => 2, 'page_href' => $href]), '<ul'), 'pagination: previous and next only');
checkSame(trim(renderTissue('tissue-pagination', [], $posts, ['list' => ['count' => 50, 'paginate' => 'Yes'], 'page' => 1, 'page_href' => $href])), '', 'pagination: nothing for a single page');
checkSame(trim(renderTissue('tissue-pagination', [], $posts, [])), '', 'pagination: nothing without a list on the page');
$gap = CmsBlocks::data(CmsBlocks::PAGINATION, [], $many, fn () => '', '/p', ['list' => ['count' => 2, 'paginate' => 'Yes'], 'page' => 20, 'page_href' => $href]);
check(count(array_filter($gap['links'], fn ($l) => $l['gap'])) === 2 && count($gap['links']) < 12, 'pagination: long ranges collapse with gaps');
$found = CmsBlocks::paginatedList([['block_type' => ['slug' => 'columns'], 'children' => [['block_type' => ['slug' => 'tissue-posts-list'], 'data' => ['count' => 4, 'paginate' => 'Yes']]]]]);
checkSame($found['count'] ?? null, 4, 'pagination: finds the list in a nested tree');
checkSame(CmsBlocks::paginatedList([['block_type' => ['slug' => 'tissue-posts-list'], 'data' => ['paginate' => 'No']]]), null, 'pagination: ignores lists without it');

// 4. Post fields
$post = $posts[1] + ['words' => 450, 'modified' => 'Mod date', 'modified_datetime' => '2026-07-01', 'author_bio' => 'Writes <i>things</i>', 'image_alt' => 'A "view"'];
$field = static fn (string $f, array $extra = []): string => trim(renderTissue('tissue-post-field', ['field' => $f] + $extra, [], ['post' => $post]));
check(str_contains($field('Title'), '<h2 class="tissue-field__title">Post 2</h2>') && str_contains($field('Title', ['heading_level' => 'h1']), '<h1') && str_contains($field('Title', ['link_title' => 'Yes']), '<a href="/p2.html">Post 2</a>'), 'post field: title');
check(str_contains($field('Excerpt'), '>Excerpt 2<'), 'post field: excerpt');
check(str_contains($field('Featured image'), 'src="/img/2.jpg" alt="A &quot;view&quot;"'), 'post field: featured image');
check(str_contains($field('Date'), '<time class="tissue-field__date" datetime="2026-06-10">Date 2</time>'), 'post field: date');
check(str_contains($field('Modified date'), 'Updated <time datetime="2026-07-01">Mod date</time>'), 'post field: modified date');
check(str_contains($field('Author name'), '>Ann<'), 'post field: author');
check(str_contains($field('Author bio'), 'Writes &lt;i&gt;things&lt;/i&gt;'), 'post field: bio escaped');
check(str_contains($field('Categories'), '<a href="/posts/category/notes.html" rel="category">Notes</a>'), 'post field: categories');
check(str_contains($field('Tags'), 'rel="tag">php</a>'), 'post field: tags');
check(str_contains($field('Time to read'), '3 min read'), 'post field: time to read (450 words at 200 wpm)');
checkSame(CmsBlocks::data(CmsBlocks::POST_FIELD, ['field' => 'Time to read'], [], fn () => '', '/p', ['post' => ['words' => 10]])['text'], '1 min read', 'post field: at least one minute');
check(str_contains($field('Read more link', ['label' => 'Keep going']), '<a class="tissue-field__more" href="/p2.html">Keep going</a>') && str_contains($field('Read more link'), '>Read more<'), 'post field: read more link');
checkSame(trim(renderTissue('tissue-post-field', ['field' => 'Title'], [], [])), '', 'post field: nothing outside a post');
checkSame(trim(renderTissue('tissue-post-field', ['field' => 'Featured image'], [], ['post' => ['title' => 'x']])), '', 'post field: no image, no output');

// 5. Previous / next
$html = renderTissue('tissue-post-nav', [], [], ['older' => $posts[2], 'newer' => $posts[0]]);
check(str_contains($html, 'rel="prev" href="/p3.html"><span>Older post</span> Post 3') && str_contains($html, 'rel="next" href="/p1.html"') && str_contains($html, '&lt;script&gt;'), 'post nav: both links, escaped');
$html = renderTissue('tissue-post-nav', ['older_label' => 'Back'], [], ['older' => $posts[2], 'newer' => null]);
check(str_contains($html, '>Back<') && !str_contains($html, 'rel="next"'), 'post nav: only the older post');
checkSame(trim(renderTissue('tissue-post-nav', [], [], [])), '', 'post nav: nothing without neighbours');

// 6. Taxonomy and archives
$html = renderTissue('tissue-categories', [], $posts);
check(str_contains($html, '<a href="/posts/category/news.html">News</a> <span class="tissue-terms__count">4</span>') && str_contains($html, '>Notes</a> <span class="tissue-terms__count">3</span>'), 'categories list: names, links, counts');
check(!str_contains(renderTissue('tissue-categories', ['counts' => 'No'], $posts), 'count">'), 'categories list: counts off');
check(substr_count(renderTissue('tissue-categories', ['limit' => 1], $posts), '<li') === 1, 'categories list: limit');
$html = renderTissue('tissue-terms', ['kind' => 'Tags'], $posts);
check(strpos($html, 'php') < strpos($html, 'cms') && str_contains($html, 'rel') === false, 'terms list: tags, most used first');
$authors = CmsBlocks::data(CmsBlocks::TERMS, ['kind' => 'Authors'], $posts, fn () => '', '/p')['terms'];
check(count($authors) === 1 && $authors[0]['name'] === 'Ann' && $authors[0]['count'] === 7 && $authors[0]['has_href'] === false, 'terms list: authors, no link without author pages');
$cloud = CmsBlocks::data(CmsBlocks::TAG_CLOUD, [], $posts, fn () => '/x', '/p')['terms'];
check($cloud[0]['name'] === 'cms' && $cloud[0]['class'] === 'tissue-cloud-1' && $cloud[1]['name'] === 'php' && $cloud[1]['class'] === 'tissue-cloud-5', 'tag cloud: alphabetical, count-weighted classes');
check(str_contains(renderTissue('tissue-tag-cloud', [], $posts), '<li class="tissue-cloud-5"><a href="/posts/tag/php.html">php</a></li>'), 'tag cloud: rendered');
checkSame(CmsBlocks::data(CmsBlocks::TAG_CLOUD, [], [['tags' => ['solo']]], fn () => '', '/p')['terms'][0]['class'], 'tissue-cloud-3', 'tag cloud: one weight when all counts match');
$html = renderTissue('tissue-archives', ['group' => 'Month', 'list_posts' => 'Yes'], $posts);
check(str_contains($html, 'July 2026') && str_contains($html, 'January 2026') && strpos($html, 'July 2026') < strpos($html, 'January 2026') && str_contains($html, 'href="/p1.html"'), 'archives: months newest first, with posts');
check(!str_contains(renderTissue('tissue-archives', ['group' => 'Year'], $posts), 'href="/p1') && str_contains(renderTissue('tissue-archives', ['group' => 'Year'], $posts), '>2026 <span'), 'archives: by year, no post list');
$html = renderTissue('tissue-archive-title', [], [], ['term' => ['kind' => 'category', 'name' => 'News & <b>Views</b>']]);
check(str_contains($html, '<h1>Category: News &amp; &lt;b&gt;Views&lt;/b&gt;</h1>'), 'archive title: kind and escaped name');
check(str_contains(renderTissue('tissue-archive-title', ['title_kind' => 'Query title', 'level' => 'h2'], [], ['term' => ['kind' => 'tag', 'name' => 'php']]), '<h2>php</h2>'), 'query title: just the name');
check(str_contains(renderTissue('tissue-archive-title', ['kind' => 'Tag', 'term' => 'cms'], [], []), '<h1>Tag: cms</h1>'), 'archive title: from the block fields');
check(str_contains(renderTissue('tissue-archive-title', [], [], []), '<h1>Posts</h1>') && str_contains(renderTissue('tissue-archive-title', ['fallback' => 'All writing'], [], []), 'All writing'), 'archive title: fallback');

// 7. Table of contents
$toc = [['id' => 'a', 'text' => 'Intro & <more>', 'level' => 2, 'href' => '#a'], ['id' => 'b', 'text' => 'Detail', 'level' => 3, 'href' => '#b']];
$html = renderTissue('tissue-toc', [], [], ['toc' => $toc]);
check(str_contains($html, '<li class="tissue-toc-l2"><a href="#a">Intro &amp; &lt;more&gt;</a></li>') && str_contains($html, 'tissue-toc-l3') && str_contains($html, '>Contents<'), 'table of contents: items, levels, escaped');
checkSame(trim(renderTissue('tissue-toc', ['min' => 3], [], ['toc' => $toc])), '', 'table of contents: hidden below the minimum');
checkSame(trim(renderTissue('tissue-toc', [], [], [])), '', 'table of contents: nothing without headings');
check(str_contains(CmsContent::render('<h2>Intro</h2><h3>Deep</h3>', ['anchors' => true, 'toc' => 'off'])['html'], 'id="intro"') && CmsContent::render('<h2>Intro</h2>', ['anchors' => true, 'toc' => 'off'])['toc'][0]['href'] === '#intro', 'table of contents: heading ids match the links');

// Definitions and republish-on-post-change
$defs = CmsTissueBlockDefs::all();
$slugs = array_column($defs, 'slug');
checkSame(count($slugs), 11, 'eleven tissue blocks');
check(count(array_unique($slugs)) === 11 && count(array_filter($slugs, fn ($s) => str_starts_with($s, 'tissue-'))) === 11, 'block slugs are unique and prefixed tissue-');
check(count(array_filter($defs, fn ($d) => $d['js'] !== '' || str_contains($d['html'], '/sneeze/') || str_contains($d['html'], '{{{') || str_contains($d['css'], '/sneeze/'))) === 0, 'blocks: no JS, no /sneeze/ calls, no raw output');
$known = array_column(CmsBlocks::definitions(), 'slug');
check(count(array_intersect($slugs, $known)) === 11 && in_array('cms_latest_posts', $known, true), 'definitions() registers them next to the 2.2 blocks');
foreach ($slugs as $slug) {
    check(CmsBlocks::kind($slug) !== null && CmsBlocks::treeShowsPosts([['block_type' => ['slug' => 'columns'], 'children' => [['block_type' => ['slug' => $slug]]]]]), "republish on post change: $slug marks its page");
}
check(CmsBlocks::treeShowsPosts([['slug' => 'tissue_toc']]), 'republish on post change: underscore slugs match too');
