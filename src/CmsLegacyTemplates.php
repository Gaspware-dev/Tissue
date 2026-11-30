<?php

declare(strict_types=1);

/**
 * Default Post and Posts templates shipped in 1.2.0 and 1.3.0 (the first Post design tab).
 * A stored template that still equals these was never edited, so CmsDesign upgrades it.
 * Do not change them.
 */
class CmsLegacyTemplates
{
    public static function postHtmlV1(): string
    {
        return CmsPublish::documentShell(<<<'HTML'
    <article class="post-article post-article--{{cms.post_width}} wrap" itemscope itemtype="https://schema.org/BlogPosting">
      {{#if cms.post_show_back}}<p class="post-article__back"><a href="{{cms.posts_url}}">← {{cms.post_back_label}}</a></p>{{/if}}
      <header class="post-article__header">
        <h1 itemprop="headline">{{post.title}}</h1>
        {{#if cms.post_show_meta}}
        {{#if post.author}}<p class="post-article__meta">{{#if post.author_url}}<a href="{{post.author_url}}">{{post.author}}</a>{{/if}}{{#unless post.author_url}}{{post.author}}{{/unless}}{{#if post.published_at}} · <time datetime="{{post.published_at}}">{{post.published_at}}</time>{{/if}}</p>{{/if}}
        {{#unless post.author}}{{#if post.published_at}}<p class="post-article__meta"><time datetime="{{post.published_at}}">{{post.published_at}}</time></p>{{/if}}{{/unless}}
        {{/if}}
      </header>
      {{#if cms.post_show_image}}{{#if post.image}}<figure class="post-article__hero"><img src="{{post.image}}" alt="" itemprop="image"></figure>{{/if}}{{/if}}
      <div class="prose post-article__body" itemprop="articleBody">{{{post.body}}}</div>
      {{#if cms.post_show_tags}}
      {{#if post.categories}}<p class="post-article__tax">{{#each post.categories}}{{#if index}} · {{/if}}{{this}}{{/each}}{{#each post.tags}} · #{{this}}{{/each}}</p>{{/if}}
      {{#unless post.categories}}{{#if post.tags}}<p class="post-article__tax">{{#each post.tags}}{{#if index}} · {{/if}}#{{this}}{{/each}}</p>{{/if}}{{/unless}}
      {{/if}}
    </article>
HTML);
    }

    public static function postCssV1(): string
    {
        return <<<'CSS'
.post-article { padding: 2.5rem 0 3.5rem; --post-measure: 42rem; }
.post-article--wide { --post-measure: 64rem; }
.post-article__back,
.post-article__header,
.post-article__body,
.post-article__tax { max-width: var(--post-measure); margin-left: auto; margin-right: auto; }
.post-article__back { margin-bottom: 1.5rem; font-size: .92rem; }
.post-article__back a { text-decoration: none; }
.post-article__header { margin-bottom: 1.75rem; }
.post-article__meta { color: var(--color-muted); font-size: .92rem; margin: .75rem 0 0; }
.post-article__hero { margin: 0 auto 1.75rem; max-width: calc(var(--post-measure) + 16rem); border-radius: var(--radius-md); overflow: hidden; }
.post-article__hero img { width: 100%; display: block; }
.post-article__tax { margin-top: 2rem; color: var(--color-muted); font-size: .9rem; }
CSS;
    }

    public static function indexHtmlV1(): string
    {
        return CmsPublish::documentShell(<<<'HTML'
    <section class="post-list post-list--{{cms.list_layout}} wrap">
      <h1>{{cms.list_heading}}</h1>
      {{#if cms.list_intro}}<p class="post-list__intro">{{cms.list_intro}}</p>{{/if}}
      <div class="post-list__items" data-cms-posts="{{posts_json}}">
        {{#each posts}}
        <article class="post-list__item">
          {{#if cms.list_show_image}}{{#if image}}<a class="post-list__media" href="{{href}}"><img src="{{image}}" alt=""></a>{{/if}}{{/if}}
          <div class="post-list__text">
            <h2><a href="{{href}}">{{title}}</a></h2>
            {{#if cms.list_show_date}}{{#if published_at}}<p class="post-list__date"><time datetime="{{published_at}}">{{published_at}}</time></p>{{/if}}{{/if}}
            {{#if cms.list_show_author}}{{#if author}}<p class="post-list__author">{{author}}</p>{{/if}}{{/if}}
            {{#if cms.list_show_excerpt}}{{#if excerpt}}<p class="post-list__excerpt">{{excerpt}}</p>{{/if}}{{/if}}
          </div>
        </article>
        {{/each}}
      </div>
      <p class="post-list__empty" data-cms-posts-empty hidden>No posts yet.</p>
      <template data-cms-post-item>
        <article class="post-list__item">
          {{#if cms.list_show_image}}<a class="post-list__media" data-cms-field="image"><img alt=""></a>{{/if}}
          <div class="post-list__text">
            <h2><a data-cms-field="title"></a></h2>
            {{#if cms.list_show_date}}<p class="post-list__date" data-cms-field="date"><time></time></p>{{/if}}
            {{#if cms.list_show_author}}<p class="post-list__author" data-cms-field="author"></p>{{/if}}
            {{#if cms.list_show_excerpt}}<p class="post-list__excerpt" data-cms-field="excerpt"></p>{{/if}}
          </div>
        </article>
      </template>
    </section>
HTML);
    }

    public static function indexCssV1(): string
    {
        return <<<'CSS'
.post-list { padding: 2.5rem 0 3.5rem; }
.post-list__intro { color: var(--color-muted); max-width: 42rem; margin: -.25rem 0 1.5rem; }
.post-list__items { display: grid; gap: 0; }
.post-list__item h2 { margin: 0 0 .35rem; font-size: 1.35rem; }
.post-list__item p { margin: 0 0 .25rem; color: var(--color-muted); }
.post-list__media { display: block; }
.post-list__media img { display: block; width: 100%; border-radius: var(--radius-md); object-fit: cover; }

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

    public static function indexJsV1(): string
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
  var text = function (root, name, value) {
    var el = field(root, name);
    if (!el) return;
    if (value) el.textContent = value;
    else el.remove();
  };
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
      text(item, 'author', post.author);
      text(item, 'excerpt', post.excerpt);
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
}
