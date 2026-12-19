<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/CmsMarkdown.php';
require_once __DIR__ . '/../src/CmsStore.php';
require_once __DIR__ . '/../src/CmsSync.php';
require_once __DIR__ . '/../src/CmsPublish.php';
require_once __DIR__ . '/../src/CmsDesign.php';
require_once __DIR__ . '/../src/CmsLegacyTemplates.php';
require_once __DIR__ . '/../src/CmsScan.php';
require_once __DIR__ . '/../src/CmsTissueBlocks.php';
require_once __DIR__ . '/../src/CmsTissueBlockDefs.php';
require_once __DIR__ . '/../src/CmsBlocks.php';
require_once __DIR__ . '/../src/CmsContent.php';
require_once __DIR__ . '/../src/CmsOutside.php';
require_once __DIR__ . '/../src/CmsPodcast.php';
require_once __DIR__ . '/../src/CmsPreflight.php';
require_once __DIR__ . '/../src/CmsBlockTypes.php';

$failures = 0;

function check(bool $ok, string $message): void
{
    global $failures;
    if ($ok) {
        echo "ok  {$message}\n";
        return;
    }
    $failures++;
    echo "FAIL {$message}\n";
}

function checkSame(mixed $actual, mixed $expected, string $message): void
{
    check($actual === $expected, $message . ' (got ' . var_export($actual, true) . ')');
}

$nav = CmsPublish::navDestinations();
checkSame(count($nav), 1, 'one nav destination');
checkSame($nav[0]['id'], 'blog', 'nav destination id');
checkSame($nav[0]['url'], 'posts.html', 'nav destination url is the blog index');
checkSame($nav[0]['auto'], false, 'nav destination is not added to the automatic menu');

$markdown = new CmsMarkdown();
$sync = new CmsSync();
$publish = new CmsPublish();
unset($markdown, $sync, $publish);

$fixture = <<<'MD'
# Title

Hello **world** with *emphasis*, __strong__, and _note_.

See [the docs](https://example.com/docs).

Use `code *stars*` in a sentence.

> A quoted line

- one
- two

1. first
2. second

```js
let x = 1;
```

---

3 < 4
MD;

$html = CmsMarkdown::toHtml($fixture);
check(str_contains($html, '<h1>Title</h1>'), 'atx heading');
check(str_contains($html, '<strong>world</strong>'), 'strong asterisks');
check(str_contains($html, '<em>emphasis</em>'), 'emphasis asterisks');
check(str_contains($html, '<strong>strong</strong>'), 'strong underscores');
check(str_contains($html, '<em>note</em>'), 'emphasis underscores');
check(str_contains($html, '<a href="https://example.com/docs">the docs</a>'), 'link');
check(str_contains($html, '<code>code *stars*</code>'), 'inline code keeps stars');
check(str_contains($html, '<blockquote><p>A quoted line</p></blockquote>'), 'blockquote');
check(str_contains($html, '<ul><li>one</li><li>two</li></ul>'), 'unordered list');
check(str_contains($html, '<ol><li>first</li><li>second</li></ol>'), 'ordered list');
check(str_contains($html, '<pre><code class="language-js">let x = 1;</code></pre>'), 'fenced code');
check(str_contains($html, '<hr>'), 'horizontal rule');
check(str_contains($html, '<p>3 &lt; 4</p>'), 'escaped paragraph');
checkSame(CmsMarkdown::toHtml("Line one\nline two"), '<p>Line one line two</p>', 'wrapped paragraph');

checkSame(CmsStore::slugify('', 'Hello World'), 'hello-world', 'slug from title');
checkSame(CmsStore::slugify('  Foo_Bar  ', 'ignored'), 'foo-bar', 'slug normalized');
checkSame(CmsStore::slugify('', '!!!'), 'post', 'empty slug fallback');
checkSame(CmsStore::stringList('a, b, a'), ['a', 'b'], 'comma list unique');
checkSame(CmsStore::blockSlug('cms_entry'), 'cms-entry', 'host stores cms_entry with a hyphen');
checkSame(CmsStore::blockSlug('cms_list'), 'cms-list', 'host stores cms_list with a hyphen');
check(CmsStore::isListSlug('cms_list') && CmsStore::isListSlug('cms-list'), 'both list slugs are the list block');

$mapped = CmsSync::mapPayload([
    'data' => [
        'items' => [
            ['id' => 7, 'title' => 'Alpha', 'content' => ['html' => '<p>Hi</p>']],
            ['id' => 8, 'title' => 'Beta'],
        ],
    ],
], [
    'list_path' => 'data.items',
    'id_path' => 'id',
    'mapping' => ['title' => 'title', 'body' => 'content.html'],
]);
check(!empty($mapped['ok']), 'list_path mapping ok');
checkSame($mapped['items'][0]['external_id'], '7', 'mapped external id');
checkSame($mapped['items'][0]['data'], ['title' => 'Alpha', 'body' => '<p>Hi</p>'], 'mapped fields');
checkSame($mapped['items'][1]['data']['body'], null, 'missing dotted path');

$whole = CmsSync::mapPayload([
    ['id' => 'x', 'title' => 'Kept'],
], ['mapping' => []]);
checkSame($whole['items'][0]['data'], ['id' => 'x', 'title' => 'Kept'], 'empty mapping stores the item');

$single = CmsSync::mapPayload(['id' => 'only', 'title' => 'Solo'], [
    'list_path' => '',
    'id_path' => 'id',
    'mapping' => [],
]);
checkSame(count($single['items']), 1, 'single object becomes one item');
checkSame($single['items'][0]['external_id'], 'only', 'single object id');
checkSame($single['items'][0]['data']['title'], 'Solo', 'single object fields');

$nested = CmsSync::mapPayload(['data' => ['item' => ['meta' => ['id' => 'z'], 'title' => 'Zed']]], [
    'list_path' => 'data.item',
    'id_path' => 'meta.id',
    'mapping' => ['title' => 'title'],
]);
checkSame($nested['items'][0]['external_id'], 'z', 'dotted id path');

$indexed = CmsSync::mapPayload([['title' => 'No id']], ['id_path' => 'missing']);
checkSame($indexed['items'][0]['external_id'], '0', 'missing id uses the index');

$missing = CmsSync::mapPayload(['data' => []], ['list_path' => 'data.missing']);
checkSame($missing['ok'], false, 'missing list_path fails');

check(CmsSync::urlError('https://example.com/posts.json') === null, 'https url accepted');
check(is_string(CmsSync::urlError('http://example.com/a')), 'plain http url rejected');
check(!CmsSync::isPublicAddress('127.0.0.1') && !CmsSync::isPublicAddress('10.0.0.5') && !CmsSync::isPublicAddress('169.254.169.254') && !CmsSync::isPublicAddress('192.168.1.1') && !CmsSync::isPublicAddress('::1') && !CmsSync::isPublicAddress('::ffff:127.0.0.1') && !CmsSync::isPublicAddress('100.64.0.1') && CmsSync::isPublicAddress('93.184.216.34'), 'private, loopback and link-local addresses are not public');
check(CmsSync::fetch('https://127.0.0.1/x.json')['ok'] === false && CmsSync::fetch('https://localhost/x.json')['ok'] === false && CmsSync::fetch('https://169.254.169.254/latest/meta-data/')['ok'] === false, 'source fetch refuses local and private hosts');
check(is_string(CmsSync::urlError('ftp://example.com/a')), 'ftp url rejected');
check(is_string(CmsSync::urlError('https://user:pass@example.com/a')), 'url credentials rejected');
check(is_string(CmsSync::urlError('')), 'blank url rejected');
$badFetch = CmsSync::fetch('ftp://example.com/posts.json');
checkSame($badFetch['ok'], false, 'fetch rejects a non-http url');

$entries = [
    ['source_id' => 2, 'external_id' => '1', 'data' => ['title' => 'News', 'slug' => 'news', 'tags' => ['php', 'cms'], 'categories' => ['writing']]],
    ['source_id' => 2, 'external_id' => '2', 'data' => ['title' => 'Other', 'slug' => 'other', 'tags' => 'design', 'categories' => ['design'], 'url' => 'https://example.com/other']],
    ['source_id' => 2, 'external_id' => '3', 'data' => ['title' => 'Third', 'tags' => ['php'], 'categories' => ['writing', 'notes']]],
    ['source_id' => 4, 'external_id' => '9', 'data' => ['title' => 'Elsewhere', 'tags' => ['php'], 'categories' => ['writing']]],
];
$tagged = CmsSync::listItems(CmsSync::entriesFor($entries, 2), 10, 'php', '');
checkSame(array_column($tagged, 'id'), ['1', '3'], 'tag filter is exact');
checkSame($tagged[0]['url'], 'posts/news.html', 'url falls back to the post path');
$categorized = CmsSync::listItems(CmsSync::entriesFor($entries, 2), 10, '', ['writing', 'missing']);
checkSame(array_column($categorized, 'title'), ['News', 'Third'], 'category list matches any exact term');
$limited = CmsSync::listItems(CmsSync::entriesFor($entries, 2), 1, '', 'writing');
checkSame(count($limited), 1, 'limit stops the list');
checkSame($limited[0]['title'], 'News', 'limit keeps the first match');
$defaulted = CmsSync::listItems(CmsSync::entriesFor($entries, 2), 0, '', '');
checkSame(count($defaulted), 3, 'limit below 1 becomes 10');
$capped = CmsSync::listItems(array_fill(0, 120, ['source_id' => 1, 'external_id' => 'n', 'data' => ['title' => 'N']]), 500, '', '');
checkSame(count($capped), 100, 'limit above 100 is capped');
checkSame($defaulted[1]['url'], 'https://example.com/other', 'explicit url is kept');

$blocks = CmsSync::overlay([
    [
        'block_type' => ['slug' => 'cms_list'],
        'data' => [
            'heading' => 'Latest',
            '_cms' => ['source_id' => '2', 'entry_key' => null],
            'limit' => 10,
            'tag' => ['php'],
        ],
        'children' => [
            [
                'block_type' => ['slug' => 'cms_entry'],
                'data' => [
                    'title' => 'Old',
                    '_cms' => ['source_id' => 2, 'entry_key' => '1'],
                ],
            ],
        ],
    ],
    [
        'slug' => 'hero',
        'data' => ['title' => 'Stay', '_cms' => ['source_id' => 2, 'entry_key' => null]],
    ],
], $entries);
checkSame($blocks[0]['data']['heading'], 'Latest', 'list binding keeps its own fields');
checkSame(array_column($blocks[0]['data']['items'], 'id'), ['1', '3'], 'compile overlay filters the list');
checkSame($blocks[0]['children'][0]['data']['title'], 'News', 'entry overlay replaces fields');
checkSame($blocks[0]['children'][0]['data']['_cms']['entry_key'], '1', 'entry overlay keeps _cms');
checkSame($blocks[1]['data']['title'], 'Stay', 'empty entry key is left alone');
$hyphenList = CmsSync::overlay([
    [
        'block_type' => ['slug' => 'cms-list'],
        'data' => ['_cms' => ['source_id' => 2, 'entry_key' => null], 'limit' => 1],
    ],
], $entries);
checkSame(array_column($hyphenList[0]['data']['items'], 'id'), ['1'], 'hyphenated list slug still lists entries');

$post = [
    'id' => 4,
    'title' => 'A & B',
    'slug' => 'a-b',
    'body_html' => '<p>Body</p>',
    'body_markdown' => 'Body',
    'excerpt' => 'Short',
    'featured_image' => 'uploads/a.jpg',
    'author_name' => 'Ada',
    'author_url' => 'https://example.com/ada',
    'categories' => ['News'],
    'tags' => ['launch'],
    'published_at' => '2024-01-02 03:04:05',
    'updated_at' => '2024-01-03 00:00:00',
    'seo_title' => 'SEO',
    'seo_description' => 'Meta <raw>',
    'status' => 'published',
];
$payload = CmsPublish::entryPayload($post);
checkSame($payload['id'], '4', 'entry id is a string');
checkSame($payload['url'], 'posts/a-b.html', 'entry url');
checkSame($payload['body'], '<p>Body</p>', 'entry body is html');

$article = CmsPublish::article($post);
check(str_contains($article, '<h1 itemprop="headline">A &amp; B</h1>'), 'article escapes the title');
check(str_contains($article, '<time datetime="2024-01-02 03:04:05">2024-01-02 03:04:05</time>'), 'article time');
check(str_contains($article, 'Ada · <time'), 'article joins author and time');
check(str_contains($article, '<img src="uploads/a.jpg"'), 'article hero');
check(str_contains($article, '<div class="prose post-article__body" itemprop="articleBody"><p>Body</p></div>'), 'article keeps clean html');
check(str_contains($article, 'News · #launch'), 'article taxonomy');

$index = CmsPublish::indexSection([
    ['title' => 'A & B', 'href' => '/posts/a-b.html', 'excerpt' => 'Short', 'published_at' => '2024-01-02'],
]);
check(str_contains($index, 'href="/posts/a-b.html"'), 'index uses the public href');
check(str_contains($index, 'A &amp; B'), 'index escapes the title');

$postTpl = CmsDesign::postHtml();
$indexTpl = CmsDesign::indexHtml();
check(str_contains($postTpl, '{{post.title}}'), 'post template prints the title');
check(str_contains($postTpl, '{{{post.body}}}'), 'post template prints the raw body');
check(str_contains($postTpl, '{{#if post.image}}'), 'post template gates the image');
check(str_contains($postTpl, '{{#each post.category_links}}'), 'post template lists categories');
check(str_contains($postTpl, '{{#each post.tag_links}}'), 'post template lists tags');
check(str_contains($postTpl, '{{post.older.href}}') && str_contains($postTpl, '{{#each post.related}}'), 'post template links other posts');
check(str_contains($postTpl, 'href="{{site.web_base}}feed.xml"'), 'post template feed link follows the site');
check(!str_contains($postTpl, '{{slot:content}}'), 'post template has no content slot');
check(!preg_match('#href="https?://#', $postTpl), 'post template has no baked feed url');
checkSame(substr_count($postTpl, '{{#if '), substr_count($postTpl, '{{/if}}'), 'post template if tags balance');
checkSame(substr_count($postTpl, '{{#unless '), substr_count($postTpl, '{{/unless}}'), 'post template unless tags balance');
checkSame(substr_count($postTpl, '{{#each '), substr_count($postTpl, '{{/each}}'), 'post template each tags balance');
check(str_contains($indexTpl, '{{#each posts}}'), 'index template lists posts');
check(str_contains($indexTpl, '{{href}}'), 'index template uses the item href');
check(str_contains($indexTpl, '{{title}}'), 'index template uses the item title');
check(str_contains($indexTpl, '{{excerpt}}'), 'index template uses the item excerpt');
check(str_contains($indexTpl, '{{date}}') && str_contains($indexTpl, '{{datetime}}'), 'index template uses the item date');
check(str_contains($indexTpl, '{{image}}'), 'index template uses the item image');
check(str_contains($indexTpl, 'href="{{site.web_base}}feed.xml"'), 'index template feed link follows the site');
check(!str_contains($indexTpl, '{{slot:content}}'), 'index template has no content slot');
checkSame(substr_count($indexTpl, '{{#if '), substr_count($indexTpl, '{{/if}}'), 'index template if tags balance');
checkSame(substr_count($indexTpl, '{{#each '), substr_count($indexTpl, '{{/each}}'), 'index template each tags balance');
check(str_contains(CmsDesign::postCss(), '.post-article'), 'post css covers the article');
check(!str_contains(CmsDesign::postCss(), '.post-list'), 'post css omits the index');
check(str_contains(CmsDesign::indexCss(), '.post-list'), 'index css covers the list');
check(!str_contains(CmsDesign::indexCss(), '.post-article'), 'index css omits the article');

$legacy = CmsPublish::legacyPostShell('https://example.com/feed.xml');
check(CmsPublish::isLegacyPostShell($legacy), 'legacy shell matches');
check(CmsPublish::isLegacyPostShell(CmsPublish::legacyPostShell('/blog/feed.xml')), 'legacy shell ignores the feed href');
check(CmsPublish::isLegacyPostShell(CmsPublish::legacyPostShell('feed.xml?a=1&amp;b=2')), 'legacy shell ignores an escaped feed href');
check(!CmsPublish::isLegacyPostShell(str_replace('{{slot:content}}', '<p>Edited</p>', $legacy)), 'edited shell is not legacy');
check(!CmsPublish::isLegacyPostShell($postTpl), 'field template is not legacy');
check(!CmsPublish::isLegacyPostShell(''), 'blank html is not legacy');
check(CmsPublish::usesContentSlot($legacy), 'legacy shell keeps the content slot');
check(CmsPublish::usesContentSlot('{{ slot:content }}'), 'content slot allows spaces');
check(!CmsPublish::usesContentSlot($postTpl), 'field template does not use the content slot');
check(!CmsPublish::usesContentSlot($indexTpl), 'index template does not use the content slot');

$fields = CmsPublish::templatePost($post, 'https://example.com/posts/a-b.html');
checkSame($fields['title'], 'A & B', 'template title stays plain');
checkSame($fields['body'], '<p>Body</p>', 'template body stays raw html');
checkSame($fields['author'], 'Ada', 'template author');
checkSame($fields['author_url'], 'https://example.com/ada', 'template author url');
checkSame($fields['image'], 'uploads/a.jpg', 'template image');
checkSame($fields['excerpt'], 'Short', 'template excerpt');
checkSame($fields['categories'], ['News'], 'template categories');
checkSame($fields['tags'], ['launch'], 'template tags');
checkSame($fields['published_at'], '2024-01-02 03:04:05', 'template published at');
checkSame($fields['href'], 'https://example.com/posts/a-b.html', 'template href');
checkSame(CmsPublish::templatePost([
    'title' => ' T ',
    'categories' => [' News ', '', 'Notes'],
    'tags' => 'launch',
    'published_at' => null,
], '/x'), [
    'title' => 'T',
    'excerpt' => '',
    'body' => '',
    'image' => '',
    'author' => '',
    'author_url' => '',
    'categories' => ['News', 'Notes'],
    'tags' => [],
    'category_links' => [['name' => 'News', 'href' => ''], ['name' => 'Notes', 'href' => '']],
    'tag_links' => [],
    'has_terms' => true,
    'authors' => [],
    'lang' => '',
    'translations' => [],
    'has_translations' => false,
    'author_links' => [],
    'has_coauthors' => false,
    'published_at' => '',
    'date' => '',
    'datetime' => '',
    'reading_time' => '1 min read',
    'href' => '/x',
    'type' => 'article',
    'is_link' => false,
    'is_note' => false,
    'link' => '',
], 'template post defaults');
checkSame(CmsPublish::indexItem($post, '/posts/a-b.html'), [
    'title' => 'A & B',
    'href' => '/posts/a-b.html',
    'excerpt' => 'Short',
    'published_at' => '2024-01-02 03:04:05',
    'date' => '2 January 2024',
    'datetime' => date('c', strtotime('2024-01-02 03:04:05')),
    'reading_time' => '1 min read',
    'image' => 'uploads/a.jpg',
    'author' => 'Ada',
    'categories' => ['News'],
    'tags' => ['launch'],
    'pinned' => false,
    'type' => 'article',
    'link' => '',
], 'index item fields');

$ldData = CmsPublish::postJsonLdData($post, 'https://example.com/posts/a-b.html', 'https://example.com/uploads/a.jpg', 'Example');
checkSame($ldData['title'], 'A & B', 'json-ld input: title');
checkSame($ldData['author']['name'], 'Ada', 'json-ld input: author');
$json = CmsPublish::jsonLdText(['@type' => 'BlogPosting', 'headline' => 'A <b> B'], ['tags' => ['launch', 'news']]);
check(str_contains($json, '\u003c') && !str_contains($json, '<'), 'json-ld text has no raw less-than');
check(str_contains($json, '"keywords":"launch, news"'), 'json-ld text carries the tags as keywords');

$second = [
    'title' => 'Two',
    'link' => 'https://example.com/posts/two.html',
    'description' => 'Second',
    'published_at' => '2024-02-03 04:05:06',
];
$feed = CmsPublish::feedXml([
    'title' => 'Example',
    'link' => 'https://example.com/',
    'self' => 'https://example.com/feed.xml',
], [
    [
        'title' => 'A & B',
        'link' => 'https://example.com/posts/a-b.html',
        'description' => 'First',
        'published_at' => '2024-01-02 03:04:05',
    ],
    $second,
]);
check(str_starts_with($feed, '<?xml version="1.0" encoding="UTF-8"?>'), 'rss declaration');
check(str_contains($feed, '<title>Example</title>'), 'rss channel title');
check(str_contains($feed, '<link>https://example.com/</link>'), 'rss channel link');
check(str_contains($feed, '<description>Posts from Example</description>'), 'rss channel description');
check(str_contains($feed, 'href="https://example.com/feed.xml"'), 'rss atom self link');
check(str_contains($feed, 'rel="self"'), 'rss atom self rel');
checkSame(substr_count($feed, '<item>'), 2, 'rss has two items');
check(str_contains($feed, '<title>A &amp; B</title>'), 'rss escapes the item title');
check(str_contains($feed, '<link>https://example.com/posts/a-b.html</link>'), 'rss first item link');
check(str_contains($feed, '<guid>https://example.com/posts/a-b.html</guid>'), 'rss guid matches the link');
check(str_contains($feed, '<link>https://example.com/posts/two.html</link>'), 'rss second item link');
check(str_contains($feed, '<description>Second</description>'), 'rss second description');
check((bool) preg_match('/<pubDate>[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} [+-]\d{4}<\/pubDate>/', $feed), 'rss pubDate');

$sitemap = CmsPublish::sitemapXml([
    ['loc' => 'https://example.com/about.html', 'lastmod' => '2024-05-01 12:00:00'],
    ['loc' => 'https://example.com/posts/index.html', 'lastmod' => '2024-05-02'],
    ['loc' => 'https://example.com/posts/a-b.html', 'lastmod' => '2024-01-03 00:00:00'],
    ['loc' => 'https://example.com/posts/two.html', 'lastmod' => '2024-02-03'],
]);
check(str_contains($sitemap, 'http://www.sitemaps.org/schemas/sitemap/0.9'), 'sitemap namespace');
checkSame(substr_count($sitemap, '<url>'), 4, 'sitemap has pages, the index, and two posts');
check(str_contains($sitemap, '<loc>https://example.com/about.html</loc><lastmod>2024-05-01</lastmod>'), 'sitemap page lastmod');
check(str_contains($sitemap, '<loc>https://example.com/posts/a-b.html</loc><lastmod>2024-01-03</lastmod>'), 'sitemap first post');
check(str_contains($sitemap, '<loc>https://example.com/posts/two.html</loc><lastmod>2024-02-03</lastmod>'), 'sitemap second post');
check(str_contains(CmsPublish::sitemapXml([['loc' => 'https://example.com/a?b=1&c=2', 'lastmod' => '2024-01-01']]), 'a?b=1&amp;c=2'), 'sitemap escapes locs');

checkSame(
    substr_count(CmsPublish::sitemapXml([null, ['loc' => ''], ['lastmod' => '2024-01-01'], ['loc' => 'https://example.com/ok.html']]), '<url>'),
    1,
    'sitemap skips entries without a loc'
);

$merged = CmsPublish::mergeSitemapUrls(
    [
        ['loc' => 'https://example.com/index.html', 'lastmod' => '2024-05-01'],
        ['loc' => 'https://example.com/posts/two.html', 'lastmod' => '2024-01-01'],
    ],
    [
        ['loc' => 'https://example.com/posts/index.html', 'lastmod' => '2024-05-02'],
        ['loc' => 'https://example.com/posts/two.html', 'lastmod' => '2024-02-03'],
        ['loc' => 'https://example.com/posts/a-b.html', 'lastmod' => '2024-01-03'],
    ]
);
checkSame(count($merged), 4, 'sitemap.urls merge appends posts once');
checkSame($merged[0]['loc'], 'https://example.com/index.html', 'sitemap.urls merge keeps host pages first');
checkSame($merged[1]['lastmod'], '2024-01-01', 'sitemap.urls merge keeps an existing entry for the same loc');
checkSame($merged[3]['loc'], 'https://example.com/posts/a-b.html', 'sitemap.urls merge appends new posts in order');
checkSame(count(CmsPublish::mergeSitemapUrls([], [])), 0, 'sitemap.urls merge of nothing is empty');

// Post file names
checkSame(CmsPublish::newPostFile('Hello, World!', '2026-11-30 09:37:12', []), 'hello-world-2026-11-30-0937', 'new post file is title-datetime');
checkSame(
    CmsPublish::newPostFile('Hello World', '2026-11-30 09:37:00', ['hello-world-2026-11-30-0937', 'hello-world-2026-11-30-0937-2']),
    'hello-world-2026-11-30-0937-3',
    'new post file avoids names in use'
);
check((bool) preg_match('/^post-\d{4}-\d{2}-\d{2}-\d{4}$/', CmsPublish::newPostFile('!!!', 'not a date', [])), 'new post file falls back to now and post');
checkSame(CmsPublish::postFile(['slug' => 'old', 'file' => 'new-2026-01-01-1200']), 'new-2026-01-01-1200', 'stored file wins');
checkSame(CmsPublish::postFile(['slug' => 'old']), 'old', 'posts without a file keep their slug');
checkSame(CmsPublish::postPath(['slug' => 'old', 'file' => '']), 'posts/old.html', 'empty file keeps the slug path');
checkSame(CmsPublish::entryPayload(['slug' => 'x', 'file' => 'x-2026-01-01-0000'])['url'], 'posts/x-2026-01-01-0000.html', 'entry url uses the file');

// posts/index.json and posts.html
$postsJson = json_decode(CmsPublish::postsJson([['title' => 'A', 'href' => '/posts/a.html']], '2026-11-30T09:00:00+00:00'), true);
checkSame($postsJson['posts'][0]['href'], '/posts/a.html', 'posts json lists items');
checkSame($postsJson['generated_at'], '2026-11-30T09:00:00+00:00', 'posts json has a timestamp');
$redirect = CmsPublish::redirectHtml('/posts.html');
check(str_contains($redirect, 'url=/posts.html') && str_contains($redirect, 'href="/posts.html"'), 'old index redirects to posts.html');
check(str_contains(CmsDesign::indexHtml(), 'data-cms-posts="{{listing.json}}"'), 'Posts template points the list at the JSON');
check(str_contains(CmsDesign::indexHtml(), 'data-cms-tag="{{listing.tag}}"') && str_contains(CmsDesign::indexJs(), "getAttribute('data-cms-tag')"), 'tag pages filter the loaded list');
check(str_contains(CmsDesign::indexHtml(), '<template data-cms-post-item>'), 'Posts template has an item shape');
check(!str_contains(CmsDesign::indexJs(), 'sneeze') && !str_contains(CmsDesign::indexJs(), 'api/'), 'posts.html script has no host calls');
check(CmsPublish::legacyIndexTemplateHtml() !== CmsDesign::indexHtml(), 'legacy Posts template differs from the new one');
checkSame(
    CmsPublish::resolvedImages('<img src="a.jpg" data-cms-i="0"><img data-cms-i=1 src=data:image/png;base64,AA==><img src="x.jpg"><img data-cms-i="2" src="b.jpg?x=1&amp;y=2">'),
    [0 => 'a.jpg', 1 => 'data:image/png;base64,AA==', 2 => 'b.jpg?x=1&y=2'],
    'resolved images read back by index'
);

// Design options and template versions
$clean = CmsDesign::clean(['list_layout' => 'cards', 'post_show_image' => '0', 'post_width' => 'huge', 'list_heading' => '  News  ', 'nope' => 1]);
checkSame($clean['list_layout'], 'cards', 'design keeps a valid choice');
checkSame($clean['post_width'], 'narrow', 'design drops an unknown choice');
checkSame($clean['post_show_image'], false, 'design reads a checkbox');
checkSame($clean['list_heading'], 'News', 'design trims text');
check(!array_key_exists('nope', $clean), 'design drops unknown keys');
checkSame(CmsDesign::clean(null), CmsDesign::defaults(), 'design defaults when nothing is stored');
check(array_keys(CmsDesign::clean([])) === array_column(CmsDesign::schema(), 'key'), 'design covers every option');
// These options are applied in PHP (dates, headings, which pages exist), not read by a template.
$phpOptions = ['author_pages', 'author_heading', 'series_label', 'list_heading', 'taxonomy_pages', 'tag_heading', 'category_heading', 'date_format', 'date_show_time', 'reading_time_label'];
foreach (CmsDesign::schema() as $option) {
    if (in_array($option['key'], $phpOptions, true)) {
        continue;
    }
    $tpl = $option['kind'] === 'post' ? CmsDesign::postHtml() : CmsDesign::indexHtml();
    if (!empty($option['in_body'])) {
        continue; // Applied to the post body by CmsContent, not by the template.
    }
    check(str_contains($tpl, 'cms.' . $option['key']), "default {$option['kind']} template reads {$option['key']}");
}
checkSame(CmsDesign::clean(['list_page_size' => '25'])['list_page_size'], 25, 'page size is a number');
checkSame(CmsDesign::clean(['list_page_size' => '-3'])['list_page_size'], 0, 'page size has a floor');
checkSame(CmsDesign::clean(['list_page_size' => 'lots'])['list_page_size'], 10, 'bad page size falls back');
check(CmsDesign::isPreviousDefault('post', CmsDesign::defaultTemplate('post')) === false
    && CmsDesign::isPreviousDefault('post', ['html' => CmsLegacyTemplates::postHtmlV1(), 'css' => CmsLegacyTemplates::postCssV1(), 'js' => '']), '1.3 Post template is recognised');
check(CmsDesign::isPreviousDefault('posts', ['html' => CmsLegacyTemplates::indexHtmlV1(), 'css' => CmsLegacyTemplates::indexCssV1(), 'js' => CmsLegacyTemplates::indexJsV1()]), '1.3 Posts template is recognised');
check(!str_contains(CmsLegacyTemplates::postHtmlV1(), 'listing.') && !str_contains(CmsPublish::documentShell('<main></main>'), "feed.xml\">\n  \n"), 'frozen shell has no head extra');

// Markdown images
checkSame(CmsMarkdown::toHtml('![A cat](uploads/my_cat.jpg)'), '<p><img src="uploads/my_cat.jpg" alt="A cat" loading="lazy"></p>', 'markdown image');
checkSame(CmsMarkdown::toHtml('[see_this](https://x.test/a_b) and _em_'), '<p><a href="https://x.test/a_b">see_this</a> and <em>em</em></p>', 'underscores inside words and urls stay');

// Dates and reading time
checkSame(CmsDesign::formatDate('2026-11-30 14:05:00', 'long'), '30 November 2026', 'long date');
checkSame(CmsDesign::formatDate('2026-11-30 14:05:00', 'us', true), 'November 30, 2026 at 2:05 PM', 'US date with time');
checkSame(CmsDesign::formatDate('2026-03-01 09:00:00', 'nb', true), '1. mars 2026 kl. 09:00', 'Norwegian date with time');
checkSame(CmsDesign::formatDate('2026-03-01 09:00:00', 'numeric'), '01.03.2026', 'numeric date');
checkSame(CmsDesign::formatDate('2026-03-01 09:00:00', 'iso'), '2026-03-01', 'iso date');
checkSame(CmsDesign::formatDate('', 'long'), '', 'no date stays empty');
checkSame(CmsDesign::readingTime(4, '{n} min read'), '4 min read', 'reading time label');
checkSame(CmsDesign::readingTime(4, 'min lesing'), '4 min lesing', 'reading time label without {n}');
checkSame(CmsPublish::readingMinutes(['body_html' => '<p>' . str_repeat('word ', 660) . '</p>']), 3, '660 words is three minutes');
checkSame(CmsPublish::readingMinutes(['body_html' => '']), 1, 'reading time is at least a minute');
checkSame(CmsPublish::plainText(['body_html' => '<p>One</p><p>Two&amp;three</p><script>x()</script>']), 'One Two&three', 'plain text from html');
$item = CmsPublish::indexItem(['title' => 'T', 'published_at' => '2026-11-30 14:05:00', 'body_html' => '<p>hi</p>'], '/posts/t.html', ['date_format' => 'nb', 'date_show_time' => false, 'reading_time_label' => '{n} min'] + CmsDesign::defaults());
checkSame([$item['date'], $item['reading_time']], ['30. november 2026', '1 min'], 'list items carry the formatted date');
check(str_starts_with($item['datetime'], '2026-11-30T14:05:00'), 'list items carry an ISO datetime');

// Tags, categories, neighbours, related
$posts = [
    ['file' => 'c', 'published_at' => '2026-03-01 00:00:00', 'tags' => ['Travel', 'Food'], 'categories' => ['Notes']],
    ['file' => 'b', 'published_at' => '2026-02-01 00:00:00', 'tags' => ['travel'], 'categories' => []],
    ['file' => 'a', 'published_at' => '2026-01-01 00:00:00', 'tags' => ['Code'], 'categories' => ['Notes']],
];
checkSame(CmsPublish::terms($posts, 'tag'), ['Travel', 'Food', 'Code'], 'tags collected once per slug');
checkSame(array_column(CmsPublish::withTerm($posts, 'tag', 'TRAVEL'), 'file'), ['c', 'b'], 'posts with a tag, any case');
checkSame(CmsPublish::termSlug('Ærlig talt & øl'), 'aerlig-talt-ol', 'term slugs transliterate');
checkSame(CmsPublish::termPath('category', 'Notes'), 'posts/category/notes.html', 'category page path');
checkSame(CmsPublish::termFeedPath('tag', 'Food'), 'posts/tag/food.xml', 'tag feed path');
$n = CmsPublish::neighbours($posts, $posts[1]);
checkSame([$n['older']['file'], $n['newer']['file']], ['a', 'c'], 'older and newer posts');
$n = CmsPublish::neighbours($posts, ['file' => 'new', 'published_at' => '2026-02-15 00:00:00']);
checkSame([$n['older']['file'], $n['newer']['file']], ['b', 'c'], 'an unsaved post is placed by date');
checkSame(CmsPublish::neighbours($posts, $posts[0])['newer'], null, 'newest post has no newer post');
checkSame(array_column(CmsPublish::related($posts, $posts[0], 3), 'file'), ['b', 'a'], 'related by tag, then by category');
checkSame(array_column(CmsPublish::related($posts, ['file' => 'x', 'tags' => ['none']], 2), 'file'), ['c', 'b'], 'related falls back to the newest');
check(CmsPublish::isRetirable('posts/old-2024-01-01-1200.html') && CmsPublish::isRetirable('posts/tag/x.xml'), 'old post pages and tag files can be retired');
check(!CmsPublish::isRetirable('posts/index.html') && !CmsPublish::isRetirable('posts.html') && !CmsPublish::isRetirable('posts/img/a.html'), 'other files are never retired');
check(CmsPublish::isScheduled(['published_at' => date('Y-m-d H:i:s', time() + 3600)]) && !CmsPublish::isScheduled(['published_at' => '2020-01-01 00:00:00']), 'future posts are scheduled');
check(CmsDesign::isPreviousDefault('post', ['html' => CmsPublish::postTemplateHtmlV1(), 'css' => CmsPublish::postTemplateCssV1(), 'js' => '']), 'old Post template is recognised');
check(CmsDesign::isPreviousDefault('posts', ['html' => CmsPublish::indexTemplateHtmlV2(), 'css' => CmsPublish::indexTemplateCssV1(), 'js' => CmsPublish::indexTemplateJsV2()]), '1.1 Posts template is recognised');
check(!CmsDesign::isPreviousDefault('posts', ['html' => CmsPublish::indexTemplateHtmlV2() . '<!-- mine -->', 'css' => '', 'js' => '']), 'an edited Posts template is left alone');
check(!CmsDesign::isPreviousDefault('posts', ['html' => CmsPublish::indexTemplateHtmlV2(), 'css' => '.mine {}', 'js' => '']), 'edited Posts css is left alone');
check(CmsDesign::isDefault('post', CmsDesign::defaultTemplate('post')), 'current Post default is the default');
check(!CmsDesign::isPreviousDefault('post', CmsDesign::defaultTemplate('post')), 'current Post default is not outdated');
check(CmsDesign::usesOptions(CmsDesign::postHtml()) && !CmsDesign::usesOptions(CmsPublish::postTemplateHtmlV1()), 'option use is detected');
foreach (['post', 'posts'] as $kind) {
    $tpl = CmsDesign::defaultTemplate($kind)['html'];
    checkSame(substr_count($tpl, '{{#if '), substr_count($tpl, '{{/if}}'), "{$kind} template if tags balance");
    checkSame(substr_count($tpl, '{{#unless '), substr_count($tpl, '{{/unless}}'), "{$kind} template unless tags balance");
    check(CmsDesign::fields($kind) !== [], "{$kind} has a field reference");
}
check(str_contains(CmsDesign::indexJs(), "'author'"), 'list script fills the author');

// Hand-made files in posts/
check(CmsScan::isCandidate('my-page.html', []), 'html file is a candidate');
check(!CmsScan::isCandidate('index.html', []), 'index is not a candidate');
check(!CmsScan::isCandidate('.hidden.html', []) && !CmsScan::isCandidate('notes.txt', []) && !CmsScan::isCandidate('index.json', []), 'dot files and other types are skipped');
check(!CmsScan::isCandidate('hello-2024-01-01-1200.html', ['hello-2024-01-01-1200']), 'files the CMS wrote are skipped');
$url = static fn (string $path): string => '/' . $path;
checkSame(CmsScan::resolveUrl('img/a.jpg', $url), '/posts/img/a.jpg', 'relative image resolved under posts/');
checkSame(CmsScan::resolveUrl('../uploads/a.jpg', $url), '/uploads/a.jpg', 'parent image resolved to the site root');
checkSame(CmsScan::resolveUrl('https://cdn.example.com/a.jpg', $url), 'https://cdn.example.com/a.jpg', 'absolute image kept');
checkSame(CmsScan::resolveUrl('/uploads/a.jpg', $url), '/uploads/a.jpg', 'root image kept');
$scan = CmsScan::parse('<html><head><meta property="og:title" content="OG &amp; title"><title>Doc</title>'
    . '<meta property="og:description" content="From OG"><meta property="og:image" content="cover.png">'
    . '<meta property="article:section" content="Guides"><meta name="keywords" content="a, b"></head>'
    . '<body><article><time datetime="2025-06-07T10:11:00">June</time><p>First</p></article></body></html>', 'guide.html', 0, $url);
checkSame($scan['title'], 'OG & title', 'og:title wins');
checkSame($scan['excerpt'], 'From OG', 'og:description used when there is no description');
checkSame($scan['featured_image'], '/posts/cover.png', 'og:image resolved');
checkSame($scan['published_at'], '2025-06-07 10:11:00', 'date from the first time element');
checkSame($scan['categories'], ['Guides'], 'section becomes a category');
checkSame($scan['tags'], ['a', 'b'], 'keywords become tags');
checkSame($scan['file'], 'guide', 'file name kept');
checkSame($scan['source'], 'file', 'marked as a hand-made file');
$bare = CmsScan::parse('<p>Just text with ünïcode</p>', 'my_old-page-2022-10-11-0930.html', 1700000000, $url);
checkSame($bare['title'], 'My old page', 'title from the file name');
checkSame($bare['published_at'], '2022-10-11 09:30:00', 'date and time from the file name');
checkSame($bare['excerpt'], 'Just text with ünïcode', 'utf-8 text kept');
checkSame(CmsScan::parse('<p>x</p>', 'plain.html', 1700000000, $url)['published_at'], date('Y-m-d H:i:s', 1700000000), 'falls back to the file time');
checkSame(CmsScan::parse('<meta name="robots" content="noindex, follow">', 'x.html', 0, $url), null, 'noindex pages are skipped');
check(CmsScan::looksLikeCmsOutput('<article class="post-article wrap" itemtype="https://schema.org/BlogPosting">'), 'CMS output is recognised');
check(!CmsScan::looksLikeCmsOutput('<article class="post">'), 'other html is not CMS output');

// Dynamic blocks
$rows = [
    ['title' => 'C', 'href' => '/c', 'published_at' => '2026-03-01 10:00:00', 'tags' => ['Launch', 'b'], 'categories' => ['News']],
    ['title' => 'B', 'href' => '/b', 'published_at' => '2026-02-01 10:00:00', 'tags' => ['launch'], 'categories' => []],
    ['title' => 'A', 'href' => '/a', 'published_at' => '2025-12-24 10:00:00', 'tags' => [], 'categories' => ['News']],
];
$href = static fn (string $kind, string $name): string => "/posts/$kind/" . CmsPublish::termSlug($name) . '.html';
$latest = CmsBlocks::data(CmsBlocks::LATEST, ['limit' => 2, 'images' => 'No'], $rows, $href, '/posts.html');
check(array_column($latest['posts'], 'title') === ['C', 'B'] && $latest['show_image'] === false && $latest['show_date'] === true, 'latest posts: limit and switches');
$latest = CmsBlocks::data(CmsBlocks::LATEST, ['tag' => 'LAUNCH', 'category' => 'news'], $rows, $href, '/posts.html');
check(array_column($latest['posts'], 'title') === ['C'], 'latest posts: tag and category filters');
check(CmsBlocks::data(CmsBlocks::LATEST, [], [], $href, '/p')['has_posts'] === false, 'latest posts: empty');
$terms = CmsBlocks::data(CmsBlocks::TAGS, ['kind' => 'Tags'], $rows, $href, '/posts.html')['terms'];
check($terms[0] === ['name' => 'Launch', 'href' => '/posts/tag/launch.html', 'count' => 2] && count($terms) === 2, 'tag list: merged spellings, counts, most used first');
check(CmsBlocks::data(CmsBlocks::TAGS, ['kind' => 'Categories'], $rows, $href, '/p')['terms'][0]['href'] === '/posts/category/news.html', 'tag list: categories');
$archive = CmsBlocks::data(CmsBlocks::ARCHIVE, [], $rows, $href, '/p');
check(array_column($archive['groups'], 'label') === ['March 2026', 'February 2026', 'December 2025'] && $archive['groups'][0]['count'] === 1, 'archive: by month, newest first');
check(array_column(CmsBlocks::data(CmsBlocks::ARCHIVE, ['group' => 'Year'], $rows, $href, '/p')['groups'], 'count') === [2, 1], 'archive: by year');
check(CmsBlocks::kind('cms-latest-posts') === CmsBlocks::LATEST && CmsBlocks::kind('cms_archive') === CmsBlocks::ARCHIVE && CmsBlocks::kind('hero') === null, 'block kinds by normalised slug');
check(CmsBlocks::treeShowsPosts([['block_type' => ['slug' => 'columns'], 'children' => [['block_type' => ['slug' => 'cms-tag-list']]]]]), 'nested post blocks are found');
check(!CmsBlocks::treeShowsPosts([['block_type' => ['slug' => 'hero'], 'children' => []]]), 'pages without post blocks are not marked');

// Media details read back from a compiled document
$compiled = '<picture><source type="image/webp" media="(max-width: 640px)" srcset="uploads/a-crop-sm.webp"><source media="(max-width: 640px)" srcset="uploads/a-crop-sm.png"><img data-cms-i="0" src="uploads/a.png" style="object-position:30% 70%" srcset="uploads/a.png 300w, uploads/a-600.png 600w" sizes="100vw"></picture><img data-cms-i="1" src="data:image/png;base64,AA==">';
$details = CmsPublish::resolvedImageDetails($compiled, static fn (string $u): string => '/' . $u);
check($details[0]['style'] === 'object-position:30% 70%' && $details[0]['srcset'] === '/uploads/a.png 300w, /uploads/a-600.png 600w', 'image details: focal style and srcset');
check(count($details[0]['sources']) === 2 && $details[0]['sources'][1] === ['media' => '(max-width: 640px)', 'type' => '', 'srcset' => '/uploads/a-crop-sm.png'], 'image details: crop sources');
check($details[1] === ['style' => '', 'srcset' => '', 'sizes' => '', 'sources' => []], 'image details: plain image');

// Activity log changes
$changes = CmsPublish::auditChanges(['title' => 'Old', 'status' => 'draft', 'tags' => ['a'], 'body_html' => '<p>x</p>'], ['title' => 'New', 'status' => 'draft', 'tags' => ['a', 'b'], 'body_html' => '<p>y</p>']);
check($changes['title'] === ['Old', 'New'] && $changes['tags'] === ['a', 'a, b'] && !isset($changes['status']) && isset($changes['body']), 'audit changes list what changed');
check(CmsPublish::auditChanges(null, ['title' => 'T'])['title'] === ['', 'T'], 'audit changes for a new post');
check(CmsPublish::postPath(['path' => 'about.html', 'file' => 'x']) === 'about.html', 'listed pages keep their own address');

// Pinned posts and series
$rows = [
    ['id' => 1, 'title' => 'One', 'file' => 'one', 'published_at' => '2026-01-01 10:00:00', 'series' => 'Trip'],
    ['id' => 2, 'title' => 'Two', 'file' => 'two', 'published_at' => '2026-01-02 10:00:00', 'pinned' => true],
    ['id' => 3, 'title' => 'Three', 'file' => 'three', 'published_at' => '2026-01-03 10:00:00', 'series' => 'trip'],
    ['id' => 4, 'title' => 'Four', 'file' => 'four', 'published_at' => '2026-01-04 10:00:00', 'pinned' => true],
    ['title' => 'Hand-made', 'file' => 'hand', 'published_at' => '2026-01-05 10:00:00', 'series' => 'Trip', 'source' => 'file'],
];
$newestFirst = array_reverse($rows);
checkSame(array_column(CmsPublish::pinnedFirst($newestFirst), 'title'), ['Four', 'Two', 'Hand-made', 'Three', 'One'], 'pinned posts first, each group newest first');
$series = CmsPublish::series($newestFirst, $rows[2]);
check($series !== null && $series['part'] === 2 && $series['total'] === 2 && array_column($series['parts'], 'title') === ['One', 'Three'], 'series: oldest first, names match across case, hand-made files left out');
check($series['previous']['title'] === 'One' && $series['next'] === null, 'series: previous and next part');
check(CmsPublish::series($newestFirst, $rows[1]) === null, 'no series without a name');
$draft = ['id' => 9, 'title' => 'Draft part', 'file' => '', 'published_at' => '2026-01-02 12:00:00', 'series' => 'Trip'];
$preview = CmsPublish::series($newestFirst, $draft);
check($preview['part'] === 2 && $preview['total'] === 3 && $preview['next']['title'] === 'Three', 'series: an unlisted post is placed by its date');
checkSame(CmsDesign::seriesLabel('Part {n} of {total} in “{series}”', 2, 5, 'Trip'), 'Part 2 of 5 in “Trip”', 'series label');
checkSame(CmsBlocks::data(CmsBlocks::LATEST, ['limit' => 2], [['title' => 'new'], ['title' => 'old', 'pinned' => true]], $href, '/p')['posts'][0]['title'], 'old', 'latest posts: pinned first');

// Revisions keep the editor fields only
$rev = CmsStore::revisionFields(['id' => 3, 'file' => 'x', 'title' => 'T', 'tags' => 'a, b', 'pinned' => 1, 'body_markdown' => '**hi**', 'body_html' => '']);
check($rev['title'] === 'T' && $rev['tags'] === ['a', 'b'] && $rev['pinned'] === true && !isset($rev['file']) && str_contains($rev['body_html'], '<strong>hi</strong>'), 'revision fields');
check(CmsPublish::auditChanges(['pinned' => false, 'series' => ''], ['pinned' => true, 'series' => 'Trip'])['pinned'] === ['no', 'yes'], 'audit shows pins and series');

// Content: anchors, TOC, callouts, footnotes, embeds, galleries, progress bar
$body = '<h2>First part</h2><p>Hello[^a] world.</p><h3>Sub</h3><p>[!tip] Be kind.</p><h2>First part</h2>'
    . '<p>https://youtu.be/dQw4w9WgXcQ</p><p><img src="/a.jpg" alt=""><img src="/b.jpg" alt="b"></p><p>[^a]: A note.</p>';
$out = CmsContent::render($body, ['toc' => 'auto', 'toc_min' => 3, 'progress' => true]);
check(count($out['toc']) === 3 && $out['toc'][2]['id'] === 'first-part-2', 'content: headings get unique ids');
check(str_contains($out['html'], 'class="cms-toc"') && str_contains($out['html'], 'href="#sub"'), 'content: table of contents');
check(str_contains($out['html'], 'cms-callout cms-callout-tip') && !str_contains($out['html'], '[!tip]'), 'content: callout');
check(str_contains($out['html'], 'href="#fn-a"') && str_contains($out['html'], 'class="cms-footnotes"') && !str_contains($out['html'], '[^a]'), 'content: footnote');
check(str_contains($out['html'], 'youtube-nocookie.com/embed/dQw4w9WgXcQ'), 'content: video embed');
check(str_contains($out['html'], 'class="cms-gallery"') && str_contains($out['html'], 'cms-progress-bar'), 'content: gallery and progress bar');
check(!str_contains($out['html'], 'sneeze/') && !str_contains($out['html'], 'plugin-assets'), 'content: no studio references');
$off = CmsContent::render('<h2>Only</h2>', ['anchors' => false]);
checkSame($off['html'], '<h2 id="only">Only</h2>', 'content: anchors can be off');
$stats = CmsContent::analyze('<p>' . str_repeat('This is a short sentence. ', 40) . '<img src="/x.jpg"></p>', ['title' => 'A decent post title here', 'tags' => ['a']]);
check($stats['words'] === 200 && count($stats['missing_alt']) === 1 && $stats['readability']['score'] > 60, 'content: analysis counts words, alt text, readability');
check($stats['seo']['total'] === 8 && $stats['seo']['passed'] >= 2, 'content: SEO checklist');

// Outside world: social text, podcast helpers, mentions, share links
$status = CmsOutside::statusText(str_repeat('Long title ', 60), 'https://x.test/p.html', ['Web Dev', 'php', 'a b c', 'four', 'five']);
check(mb_strlen($status) <= 500 && str_contains($status, 'https://x.test/p.html') && str_contains($status, '#WebDev') && !str_contains($status, '#five'), 'status text fits and keeps the link and four tags');
$bsky = CmsOutside::blueskyRecord('Åpent brev', 'https://x.test/å.html');
checkSame(substr($bsky['text'], $bsky['facets'][0]['index']['byteStart'], $bsky['facets'][0]['index']['byteEnd'] - $bsky['facets'][0]['index']['byteStart']), 'https://x.test/å.html', 'bluesky link facet counts bytes');
checkSame(CmsPodcast::duration('75'), '01:15:00', 'podcast minutes');
checkSame(CmsPodcast::duration('1:05:30'), '01:05:30', 'podcast hours');
checkSame(CmsPodcast::duration('soon'), '', 'podcast duration rejects text');
checkSame(CmsPodcast::mimeFor('uploads/a.M4A'), 'audio/mp4', 'podcast mime from extension');
check(str_contains(CmsOutside::shareButtons('https://x.test/p', 'Hi', ['mastodon', 'bluesky', 'nope'], 'Share', 'fosstodon.org'), 'https://fosstodon.org/share?text='), 'share links use the configured Mastodon server');
checkSame(CmsOutside::shareButtons('https://x.test/p', 'Hi', ['nope']), '', 'no known service, no share links');
checkSame(CmsOutside::newsletterForm('bad name!'), '', 'newsletter form rejects a bad name');
checkSame(CmsOutside::plausibleScript('plausible.io', 'not a host'), '', 'Plausible script rejects a bad site');
check(str_contains(CmsOutside::mentions([['author' => '', 'url' => 'https://a.test/x', 'type' => 'in-reply-to', 'text' => 'Reply', 'at' => '']]), 'a.test</a> replied: Reply'), 'mentions fall back to the host name');

// Orphan files in posts/
$items = [
    ['name' => 'a.html', 'type' => 'file', 'size' => 10, 'modified' => 1],
    ['name' => 'index.html', 'type' => 'file', 'size' => 10, 'modified' => 1],
    ['name' => 'owned.html', 'type' => 'file', 'size' => 10, 'modified' => 1],
    ['name' => 'old.html', 'type' => 'file', 'size' => 10, 'modified' => 1],
    ['name' => 'pic.jpg', 'type' => 'file', 'size' => 10, 'modified' => 1],
    ['name' => 'img', 'type' => 'dir', 'size' => null, 'modified' => 1],
    ['name' => '.hidden.html', 'type' => 'file', 'size' => 10, 'modified' => 1],
];
$orph = CmsScan::orphanFiles($items, ['owned'], ['old'], ['a']);
checkSame(array_column($orph, 'name'), ['a', 'old'], 'orphan files: skips index, owned names, non-html and dot files');
checkSame([$orph[0]['ignored'], $orph[0]['written'], $orph[1]['ignored'], $orph[1]['written']], [true, false, false, true], 'orphan files: ignored and written flags');
$page = '<html><head><title>T</title></head><body><nav>Menu</nav><article><h1>T</h1><p>One</p><script>x()</script><p>Two</p></article></body></html>';
checkSame(CmsScan::bodyHtml($page), '<p>One</p><p>Two</p>', 'adopt body: article without heading, scripts');
$cms = '<html><body><article class="post-article"><header><h1>T</h1></header><div class="prose post-article__body" itemprop="articleBody"><h1>Keep</h1><p>Body</p></div></article></body></html>';
checkSame(CmsScan::bodyHtml($cms), '<h1>Keep</h1><p>Body</p>', 'adopt body: a CMS post keeps only its body');
checkSame(CmsScan::bodyHtml('<p>bare</p>'), '<p>bare</p>', 'adopt body: bare fragment');

// Preflight and privacy hooks
checkSame(CmsPreflight::slugOfPath('posts/tag/a.html'), 'posts/tag/a', 'generated pages: slug of a path');
$found = CmsPreflight::findings([['title' => 'Hi', 'slug' => 'hi', 'excerpt' => ''], ['title' => 'Ok', 'slug' => 'ok', 'excerpt' => 'Summary']], false);
checkSame(array_column($found, 'slug'), ['posts/hi', 'posts'], 'preflight findings: missing excerpt and feed');
checkSame($found[0]['group'], 'seo', 'preflight findings: group');
checkSame(CmsPreflight::findings([['title' => 'Ok', 'slug' => 'ok', 'excerpt' => 'S']], true), [], 'preflight findings: clean site');
checkSame(CmsPreflight::findings([], false), [], 'preflight findings: no posts, no feed finding');
checkSame(count(CmsPreflight::appendFindings([], [['group' => 'nope', 'title' => 't', 'slug' => 's', 'detail' => 'd']])), 0, 'preflight findings: unknown group dropped');
$d = CmsPreflight::disclosures(['plausible' => true, 'post_comments' => true], ['author_name' => 'Ann', 'author_url' => 'https://a.test']);
checkSame(array_column($d, 'category'), ['statistics', 'form', 'other'], 'privacy disclosures: plausible, comments, author');
checkSame($d[2]['label'], 'Author name and link', 'privacy disclosures: author label');
checkSame(array_column(CmsPreflight::disclosures(['plausible' => false, 'post_comments' => true], null), 'label'), [], 'privacy disclosures: comments only on post pages');
checkSame(CmsPreflight::appendDisclosures('x', $d), 'x', 'privacy disclosures: non-list value untouched');

require __DIR__ . '/blocks.php';

if ($failures > 0) {
    fwrite(STDERR, "{$failures} failed\n");
    exit(1);
}

echo "all passed\n";

// Plugin API 7
$manifest = json_decode((string) file_get_contents(__DIR__ . '/../plugin.json'), true);
checkSame($manifest['api'] ?? null, 9, 'plugin.json declares API 9');
$source = (string) file_get_contents(__DIR__ . '/../Plugin.php');
check(str_contains($source, '$api->generatedPages('), 'blog index and term pages come from generatedPages()');
foreach (['method_exists(', "'preflight.documents'"] as $needle) {
    check(!str_contains($source, $needle), 'no ' . $needle . ' workaround in Plugin.php');
}
check(!str_contains((string) file_get_contents(__DIR__ . '/../assets/cms-app.js'), 'window.confirm'), 'studio confirmations use sneeze.studio.confirm');
