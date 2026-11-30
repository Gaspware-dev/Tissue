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
        return 'posts/' . self::postFile($post) . '.html';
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
     * Plain text for the Post template. body is raw HTML for {{{post.body}}}.
     *
     * @param array<string, mixed> $post
     * @return array{
     *   title: string,
     *   excerpt: string,
     *   body: string,
     *   image: string,
     *   author: string,
     *   author_url: string,
     *   categories: list<string>,
     *   tags: list<string>,
     *   published_at: string,
     *   href: string
     * }
     */
    public static function templatePost(array $post, string $href): array
    {
        return [
            'title' => trim((string) ($post['title'] ?? '')),
            'excerpt' => trim((string) ($post['excerpt'] ?? '')),
            'body' => (string) ($post['body_html'] ?? ''),
            'image' => trim((string) ($post['featured_image'] ?? '')),
            'author' => trim((string) ($post['author_name'] ?? '')),
            'author_url' => trim((string) ($post['author_url'] ?? '')),
            'categories' => self::labels($post['categories'] ?? []),
            'tags' => self::labels($post['tags'] ?? []),
            'published_at' => trim((string) ($post['published_at'] ?? '')),
            'href' => $href,
        ];
    }

    /**
     * One row for {{#each posts}} on the Posts template.
     *
     * @param array<string, mixed> $post
     * @return array{title: string, href: string, excerpt: string, published_at: string, image: string, author: string, categories: list<string>, tags: list<string>}
     */
    public static function indexItem(array $post, string $href): array
    {
        return [
            'title' => trim((string) ($post['title'] ?? '')),
            'href' => $href,
            'excerpt' => trim((string) ($post['excerpt'] ?? '')),
            'published_at' => trim((string) ($post['published_at'] ?? '')),
            'image' => trim((string) ($post['featured_image'] ?? '')),
            'author' => trim((string) ($post['author_name'] ?? '')),
            'categories' => self::labels($post['categories'] ?? []),
            'tags' => self::labels($post['tags'] ?? []),
        ];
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

    public static function postTemplateHtml(): string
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

    /**
     * Layout for posts.html. The list is rendered at publish time, and the template script
     * reloads it from posts/index.json so newly published posts show without a rebuild.
     * Items marked data-cms-field are filled from the JSON; the <template> is the item shape.
     */
    public static function indexTemplateHtml(): string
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

    /**
     * Template script for posts.html. Plain browser JS with no host calls, so it keeps
     * working when the sneeze/ folder is removed. ?tag= and ?category= filter the list.
     */
    public static function indexTemplateJs(): string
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

    public static function postTemplateCss(): string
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

    public static function indexTemplateCss(): string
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

    private static function documentShell(string $main): string
    {
        $main = rtrim($main);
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
  <link rel="alternate" type="application/rss+xml" title="{{site.title}} posts" href="{{site.web_base}}feed.xml">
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
