# CMS

A Sneeze plugin for Markdown posts, a remote JSON cache, and static publish to `posts/`, `posts.html`, `feed.xml`, and `sitemap.xml`. It targets the Sneeze v2.0.0-rc.1 plugin API (manifest `api: 1`, see [Plugin-API: V2.0.0-RC1](https://github.com/Gaspware-dev/sneeze/wiki/Plugin-API:-V2.0.0-RC1)) and talks to the host only through `PluginApi`.

## Install

Zip this directory so `plugin.json` sits at the archive root, then upload that zip from the studio Plugins screen.

You can also copy this directory to `sneeze/data/plugins/cms` and enable it there. The copy lives under `data/plugins`, so Update Sneeze leaves it in place.

The plugin needs PHP 8.2 or newer and Sneeze 2.0.0-rc.1 or newer. It has no Composer dependencies.

## Posts

Editors and admins both get the CMS workspace, listed under Content in the studio sidebar. A post has a title, slug, status, Markdown body, excerpt, featured image, author, categories, tags, publish time, and SEO fields. Saving turns the Markdown into HTML and stores the post in this plugin’s options.

### Files

A post gets its file name the first time it is published: `posts/{title}-{YYYY-MM-DD-HHMM}.html`, from the title and the publish time, for example `posts/hello-world-2026-11-30-0937.html`. A number is added if that name is taken. The name never changes after that, so renaming a post or changing its slug keeps its URL. Posts published before version 1.1.0 keep their old `posts/{slug}.html` name.

`posts.html` at the site root lists every published post. It is rendered with the full list at publish time, so it works without JavaScript and for search engines. Its script then loads `posts/index.json` and redraws the list from it, so the page always shows what the last publish wrote to `posts/`. `posts.html?tag=launch` and `posts.html?category=news` filter the list. The old `posts/index.html` is now a redirect to `posts.html`. If a Sneeze page with slug `posts` exists, that page keeps `posts.html` and the CMS does not overwrite it.

Everything the plugin publishes is a plain static file: post HTML, `posts.html` with an inline script, `posts/index.json`, `feed.xml`, and images in the published asset folder (small images are inlined). Nothing calls the studio, so deleting the `sneeze/` folder leaves posts, the list, the feed, and the sitemap working.

### Hand-made files in posts/

You can also put HTML files in `posts/` yourself, by FTP or any other way. Every publish scans `posts/` and lists those files on `posts.html`, in `posts/index.json`, in `sitemap.xml`, and in `feed.xml`, sorted by date together with CMS posts. The CMS never changes these files.

For each file it reads:

- **Title:** `og:title`, then `<title>`, then the first `<h1>`, then the file name.
- **Excerpt:** the meta description or `og:description`, then the first paragraph (up to 220 characters).
- **Image:** `og:image`, then the first image in `<article>` or `<main>`. A relative path is resolved from `posts/`.
- **Date:** `article:published_time`, then the first `<time datetime>`, then `<meta name="date">`, then a date at the end of the file name (`name-2026-11-30.html` or `name-2026-11-30-0937.html`), then the file's modified time.
- **Author, categories, tags:** `author`, `article:section`, and `article:tag` (or `keywords`).

A file with `<meta name="robots" content="noindex">` is not listed. Neither is `posts/index.html`, or any file the CMS wrote, including files of posts that were since unpublished or deleted.

The Posts tab shows the files it found under **Other files in posts/**. A file added after the last publish appears once you publish again. Without Sneeze (after deleting `sneeze/`), nothing rescans the folder, so a new file only shows on `posts.html` if you add it to `posts/index.json` yourself. The JSON is a plain list of `{title, href, excerpt, published_at, image, author, categories, tags}`.

### Designing post pages

Open the CMS workspace and choose **Post design** (admins only, like the Library). It has two pages to design: **Post page**, the layout of every post file, and **Post list**, which is `posts.html`.

- **Layout options** cover the common changes without code. For a post page: text width, a link back to the list and its text, author and date, featured image, categories and tags. For the list: heading, intro text, a list, grid, or cards layout, and which of images, dates, authors, and excerpts to show.
- **The preview** beside the options updates as you change them. Pick which published post to preview with, and switch between desktop and mobile width. With nothing published yet, it uses a sample post.
- **Edit the template code** opens the HTML, CSS, and script of the same template, with a list of fields you can click to insert at the cursor (`{{post.title}}`, `{{{post.body}}}`, the `{{#each posts}}` loop, and so on). The preview follows your typing.
- **Save** stores the options and any code changes. **Save and publish posts** also rewrites every post file and `posts.html`. **Reset this template to the default** brings back the built-in template.

The options are read by the default templates through `{{cms.…}}` fields. If a template's code no longer uses them, the Design tab says so and the options do nothing until you reset it.

The two templates are still ordinary Sneeze templates named Post and Posts, so they also appear in the Library. A template that still matches an earlier built-in default is upgraded automatically when the plugin updates. One you have edited is left alone.

On `posts.html`, the script redraws the element with `data-cms-posts="{{posts_json}}"` from `posts/index.json`, using `<template data-cms-post-item>` as the shape of one item (`data-cms-field` is `title`, `image`, `date`, `author`, or `excerpt`). Remove either and the list stays as rendered at publish time.

### Publishing

Publish posts writes every post file, then `posts/index.json`, `posts.html`, the `posts/index.html` redirect, and `feed.xml`, then rewrites `sitemap.xml`. Publishing the whole site or a single page writes the same files.

The plugin does not own `sitemap.xml`. It adds `posts.html` and every published post to the host sitemap through the `sitemap.urls` filter, so every sitemap Sneeze writes (publish, publish all, archive, delete, rollback) keeps the posts, and archived pages stay out.

Drafts stay out of the built-in cache and out of the static files. Deleting a post, or setting it back to draft, leaves its HTML file in place.

## Remote sources

Only an admin sees Remote sources. A source is an `http` or `https` JSON URL, a list path, an id path, and a field mapping. Sync now fetches that URL, upserts entries by external id, and copies matching entries onto bound blocks.

The plugin always keeps one source named Built-in posts. It can be renamed. It cannot be deleted, and its config does not change. Published posts are that source’s entries.

The CMS panel under the Write tab binds the selected block. A CMS list block chooses a source. Any other block chooses a source and an entry, and choosing an entry fills that block’s fields.

## Disable and delete

Disabling the plugin stops new post publishes. The last post HTML and feed stay on disk. The next sitemap Sneeze writes no longer lists the posts. Deleting the plugin in the studio deletes its `plugin_options`.

## Tests

`php tests/run.php` checks the Markdown subset, JSON mapping (including a single object), tag, category, and limit filtering, RSS and sitemap output for two posts, and the `sitemap.urls` merge. It does not boot Sneeze.

`SNEEZE_DIR=/path/to/sneeze php tests/integration.php` boots the plugin inside a Sneeze checkout with a throwaway SQLite database and site folder. It checks the studio contributions, saves posts through the plugin routes, runs a full publish, archives a page, and checks the post files, feed, and sitemap.
