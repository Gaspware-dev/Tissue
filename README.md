# CMS

A Sneeze plugin for blog posts, a remote JSON cache, and static publish to `posts/`, `posts.html`, tag and category pages, feeds, and `sitemap.xml`. It is written for Plugin API 5 (manifest `"api": 5`, see [Plugin-API-v5](https://github.com/Gaspware-dev/sneeze/wiki/Plugin-API-v5)) and talks to the host only through `PluginApi`. It uses the later additions to API 5 (page fields, `block.data`, `head.tags`, `renderFeed`, `rebuildPages`, slug prefixes) when the host has them, and still runs on the first API 5 release without them.

## Install

Zip this directory so `plugin.json` sits at the archive root, then upload that zip from the studio Plugins screen.

You can also copy this directory to `sneeze/data/plugins/cms` and enable it there. The copy lives under `data/plugins`, so Update Sneeze leaves it in place.

The plugin needs PHP 8.2 or newer and a Sneeze that speaks Plugin API 5. On a Sneeze from before the API 5 additions, pages cannot be listed on posts.html, the Latest posts, Tag list and Post archive blocks show the posts as of the page's last publish only, and the feeds are written by the plugin itself. It has no Composer dependencies. Version 1.3 of this plugin is the last one for API 1 hosts.

## Posts

Editors and admins both get the CMS workspace, listed under Content in the studio sidebar. A post has a title, slug, status, body, excerpt, featured image, author, categories, tags, series, a pin, publish date, and SEO fields. Posts are stored in this plugin’s options.

### The post list

The Posts tab lists every post in a table with its status, categories and tags, and date. Filter it to Published, Scheduled, Drafts, Pinned, or Trash, and search titles, tags and series. Tick posts (or the box in the header for every post shown) to act on them together: **Publish**, **Unpublish**, **Pin** or **Unpin**, **Add a tag**, **Remove a tag**, **Add a category**, **Set the category**, **Put in a series**, or **Move to trash**. Publish and Unpublish also publish the post files, so the site follows straight away; the other actions only save, like editing a post, and **Publish posts** puts them on the site. A post with edits that were never saved shows **Unsaved edits**.

### The post editor

**New post**, or clicking a post, opens the post on a page of its own (the address ends in `#post-12`, so a reload comes back to it). The title and the body fill the middle; everything else is in the sidebar on the right: **Publishing** (status, publish date, pin, slug), **Categories, tags and series**, **Featured image** (with a thumbnail, Library, Upload, Remove), **Excerpt**, **Author**, **SEO and social** (a search result preview and length counters for the SEO title and meta description, the social image, canonical URL, and search engine visibility), and **Revisions**. **Save** stores the post; **Save and publish** sets it to Published, saves it, and publishes the post files. Ctrl+S or Cmd+S saves. **← All posts** goes back to the list.

**Autosave.** Edits that are not saved yet are kept in this browser a second after you stop typing, per post. Open the post again, even after closing the studio, and the editor offers to restore them. Saving clears them.

**Revisions.** Every save keeps the version before it, up to the last 25 per post (bulk actions keep one too). Click one under **Revisions** to see what is different from the editor now: the fields that changed, and the body text word by word. **Restore this version** puts its content in the editor, keeping the current status, date and pin; save to keep it.

**Trash.** Deleting a post moves it to the trash. It leaves the site at the next publish (its file becomes a redirect to `posts.html`, as before) and stays in the Trash filter for 30 days, then it and its revisions are deleted for good. **Restore** brings it back as a draft at its old address. **Delete for good** and **Empty trash** do not wait.

### Pinned posts and series

A pinned post comes first on `posts.html`, the tag and category pages, `posts/index.json`, and **Latest posts** blocks, with a **Pinned** label on the default list. Feeds, the older and newer links, and related posts stay in date order.

Posts with the same **Series** name (case does not matter) form a series, ordered by publish date. Each post page in it gets a box that says **Part 2 of 4 in “Road trip”** and lists every part, and links to the previous and next part under the text. The text and labels are layout options under Post design. Templates get `{{post.series.label}}`, `{{post.series.part}}`, `{{post.series.total}}`, `{{#each post.series.parts}}` (`{{title}}`, `{{href}}`, `{{part}}`, `{{is_current}}`), `{{post.series.previous}}` and `{{post.series.next}}`; list items get `{{pinned}}`.

The body is written in the same text editor as the rest of the studio (Quill), and the code in Post design and the source field mapping use the studio’s code editor (CodeMirror). Both follow the studio’s **Visual editors** setting: with it off, the body is a plain HTML box and code is edited in plain text boxes. Posts written in Markdown by earlier versions open in the text editor and are saved as HTML from then on.

### Writing

- **Images.** The media library's focal point and small and medium crops apply to the featured image on post pages, the server-rendered lists, and the blocks (Sneeze adds them when it compiles), and `posts/index.json` carries them too (`image_style`, `image_srcset`, `image_sources`) so the list `posts.html` redraws keeps them. The featured image's alt text comes from the library (`{{post.image_alt}}`). **Insert image** (or the image button in the editor toolbar) opens the studio media library and puts the image at the cursor. **Upload image**, or dropping or pasting image files into the body, uploads them with the studio upload queue, tags them `cms`, and inserts them. Images show in the editor straight away. The featured image has **Library** and **Upload** buttons, and the Open Graph image a **Library** button. The post stores the image’s public `uploads/…` path, so published pages never point at the studio.
- **Preview** shows the post as it is in the form, inside the real Post template with the saved layout options, the site header and footer, tags, and older, newer, and related posts. Nothing is saved or published.
- **Scheduling.** Set the status to Published and pick a future publish date. The post stays off the site (no file, not on `posts.html`, not in feeds, tag pages, or the sitemap) until that time. It goes live on the first run of Sneeze’s scheduler after that time (the `scheduler.run` hook): on the minute when a cron job calls Sneeze, otherwise the next time someone uses the studio.

### Files

A post gets its file name the first time it goes live: `posts/{title}-{YYYY-MM-DD-HHMM}.html`, from the title and the publish time, for example `posts/hello-world-2026-11-30-0937.html`. A number is added if that name is taken. The name never changes after that, so renaming a post or changing its slug keeps its URL. Posts published before version 1.1.0 keep their old `posts/{slug}.html` name.

`posts.html` at the site root lists every published post. It is rendered with the full list at publish time, so it works without JavaScript and for search engines. Its script then loads `posts/index.json` and redraws the list from it, so the page always shows what the last publish wrote to `posts/`. The script adds a search box (titles, excerpts, authors, tags, and the first 2,000 characters of each post, all in the visitor’s browser) and shows the list a page at a time with a **Show more** button. `?q=`, `?tag=`, and `?category=` in the URL search and filter it.

Each tag and category gets its own page and RSS feed: `posts/tag/{tag}.html` and `posts/tag/{tag}.xml`, `posts/category/{category}.html` and `.xml`. They use the same Posts template, list only that tag’s posts, and are in the sitemap. Tags on post pages link to them. Turn them off in Post design to link tags to `posts.html?tag=…` instead. The old `posts/index.html` is now a redirect to `posts.html`. If a Sneeze page with slug `posts` exists, that page keeps `posts.html` and the CMS does not overwrite it.

Everything the plugin publishes is a plain static file: post HTML, `posts.html` and the tag pages with an inline script, `posts/index.json`, the feeds, and images in the published asset folder (small images are inlined). Nothing calls the studio, so deleting the `sneeze/` folder leaves posts, the list, the feed, and the sitemap working.

### Pages listed with the posts

Any Sneeze page can show up with the posts. Open the page settings and tick **List on posts.html**. The fields below it are the page's post details: **Post author**, **Post date** (empty uses the date the page was published), **Post category**, **Post tags**, and **Post image** (shown in post lists, and the page's social image when SEO & social has none). The **CMS** box under them says whether the page is listed, shows posts, or owns `posts.html`.

The page keeps its own address. When it is published, `posts.html`, `posts/index.json`, the feeds, and the tag and category pages are rewritten to include it, and the page gets article tags in its `<head>` (`article:published_time`, `article:author`, `article:section`, `article:tag`, `og:type` article). It is already in the sitemap, site search and llms.txt as a page, so it is not added there twice. Renaming it moves it on the list at its next publish and is logged with the old and new address. Untick the box and publish to take it off.

### Blocks that list posts

Three blocks in the **cms** group show posts on any page: **Latest posts** (how many, filter by tag or category, images, dates, excerpts, a link to all posts), **Tag list** (tags or categories, linked to their pages, with counts), and **Post archive** (posts grouped by month or year). They list CMS posts, hand-made files, and listed pages, and are filled in when the page is compiled (the `block.data` hook). A page that uses one is remembered when it is saved, and **Publish posts** (and a scheduled post going live) republishes those pages with `rebuildPages()`, so they never show an old list. A global section with one of these blocks makes every page republish.

The site gets a link to the posts feed in every page's `<head>` once `feed.xml` exists.

The `posts/` address prefix is reserved for the CMS: the studio refuses to create or rename a page into `posts/…`. Sneeze also refuses a new page with the slug `posts` itself; a `posts` page that already exists keeps working and keeps `posts.html`.

### Hand-made files in posts/

You can also put HTML files in `posts/` yourself, by FTP or any other way. Every publish scans `posts/` and lists those files on `posts.html`, in `posts/index.json`, in `sitemap.xml`, and in `feed.xml`, sorted by date together with CMS posts. The CMS never changes these files.

For each file it reads:

- **Title:** `og:title`, then `<title>`, then the first `<h1>`, then the file name.
- **Excerpt:** the meta description or `og:description`, then the first paragraph (up to 220 characters).
- **Image:** `og:image`, then the first image in `<article>` or `<main>`. A relative path is resolved from `posts/`.
- **Date:** `article:published_time`, then the first `<time datetime>`, then `<meta name="date">`, then a date at the end of the file name (`name-2026-11-30.html` or `name-2026-11-30-0937.html`), then the file's modified time.
- **Author, categories, tags:** `author`, `article:section`, and `article:tag` (or `keywords`).

A file with `<meta name="robots" content="noindex">` is not listed. Neither is `posts/index.html`, or any file the CMS wrote, including files of posts that were since unpublished or deleted.

The Posts tab shows the files it found under **Other files in posts/**. A file added after the last publish appears once you publish again. Without Sneeze (after deleting `sneeze/`), nothing rescans the folder, so a new file only shows on `posts.html` if you add it to `posts/index.json` yourself. The JSON is a plain list of `{title, href, excerpt, published_at, date, datetime, reading_time, image, author, categories, tags, text}`; only `title` and `href` are required.

### Designing post pages

Open the CMS workspace and choose **Post design** (admins only, like the Library). It has two pages to design: **Post page**, the layout of every post file, and **Post list**, which is `posts.html`.

- **Layout options** cover the common changes without code. For a post page: text width, a link back to the list and its text, author and date, reading time, featured image, categories and tags, links to the older and newer post and their labels, and related posts and their heading. For the list: heading, intro text, a list, grid, or cards layout, which of images, dates, reading time, authors, and excerpts to show, the search box and its text, how many posts show before **Show more**, the text when nothing is found, and whether tags and categories get their own pages (with their headings). Both pages share the date format (30 November 2026, November 30, 2026, 30. november 2026, 30.11.2026, or 2026-11-30, with or without the time) and the reading time text (`{n} min read`).
- **The preview** beside the options updates as you change them. Pick which published post to preview with, and switch between desktop and mobile width. With nothing published yet, it uses a sample post.
- **Edit the template code** opens the HTML, CSS, and script of the same template, with a list of fields you can click to insert at the cursor (`{{post.title}}`, `{{{post.body}}}`, the `{{#each posts}}` loop, and so on). The preview follows your typing.
- **Save** stores the options and any code changes. **Save and publish posts** also rewrites every post file and `posts.html`. **Reset this template to the default** brings back the built-in template.

The options are read by the default templates through `{{cms.…}}` fields. If a template's code no longer uses them, the Design tab says so and the options do nothing until you reset it.

Templates that still match the 2.2.0 defaults are upgraded to the 2.2.1 ones, which add the series box and the Pinned label. The two templates are still ordinary Sneeze templates named Post and Posts, so they also appear in the Library. A template that still matches an earlier built-in default is upgraded automatically when the plugin updates. One you have edited is left alone.

On `posts.html` and the tag pages, the script redraws the element with `data-cms-posts="{{listing.json}}"` from `posts/index.json`, keeping only posts with its `data-cms-tag` or `data-cms-category`, using `<template data-cms-post-item>` as the shape of one item (`data-cms-field` is `title`, `image`, `date`, `reading_time`, `author`, or `excerpt`). `data-cms-search`, `data-cms-more`, and `data-cms-page-size` wire the search box and paging. Remove `data-cms-posts` or the template and the list stays as rendered at publish time. Templates from before 2.0 keep working on `posts.html`; on tag pages they show the list as rendered.

Post pages get `{{post.date}}`, `{{post.datetime}}`, `{{post.reading_time}}`, `{{#each post.tag_links}}` and `{{#each post.category_links}}` (`{{name}}`, `{{href}}`), `{{post.older}}` and `{{post.newer}}` (`{{post.older.title}}`, `{{post.older.href}}`), and `{{#each post.related}}`: up to three posts that share the most tags and categories, then the newest. The list gets `{{listing.heading}}`, `{{listing.is_term}}`, and `{{listing.feed}}`, and every item in `{{#each posts}}` has `{{date}}`, `{{datetime}}`, and `{{reading_time}}`.

### Publishing

Publish posts writes every post file, then `posts/index.json`, `posts.html`, the `posts/index.html` redirect, `feed.xml`, and the tag and category pages and feeds, then rewrites `sitemap.xml`. Publishing the whole site or a single page writes the same files.

The plugin does not own `sitemap.xml`. It adds `posts.html`, every published post, and the tag and category pages to the host sitemap through the `sitemap.urls` filter, so every sitemap Sneeze writes (publish, publish all, archive, delete, rollback) keeps the posts, and archived pages stay out.

Drafts and scheduled posts stay out of the built-in cache and out of the static files. When a post is deleted, set back to draft, or rescheduled, the next publish replaces its file with a small redirect to `posts.html`, so old links and bookmarks still land somewhere. A tag or category with no posts left gets the same redirect, and its feed is removed. The CMS keeps a list of every file it has written (the `written_paths` option), and only ever turns those into redirects.

Posts are also in Sneeze’s own site search (`search-index.json`, which the Search block reads) through `search.entries`, and in `llms.txt` under a **Posts** heading through `llms.entries`, hand-made files included. Publish posts refreshes those files with `refreshSiteFiles()`, together with the sitemap.

`feed.xml` and the tag and category feeds are RSS rendered by Sneeze (`renderFeed()`), so other plugins can add entries through `feed.entries` (feed id `cms`, or `cms:posts/tag/{tag}.xml`).

Deploys (Sneeze’s FTP, SFTP, S3, and Netlify targets) send `posts.html`, the JSON, the feeds, the tag pages, the redirects, and every file in `posts/` through the `deploy.files` filter. Replacing an image in the media library republishes the posts that show it. Publishing, saving, trashing, restoring and deleting posts, bulk actions, and saving the design are written to the activity log as `cms.*`, with a one-line summary and, for an edited post, the fields that changed (before and after).

## Remote sources

Only an admin sees Remote sources. A source is an `http` or `https` JSON URL, a list path, an id path, and a field mapping. Sync now fetches that URL, upserts entries by external id, and copies matching entries onto bound blocks.

The plugin always keeps one source named Built-in posts. It can be renamed. It cannot be deleted, and its config does not change. Published posts are that source’s entries.

The CMS panel under the Write tab binds the selected block. A CMS list block chooses a source. Any other block chooses a source and an entry, and choosing an entry fills that block’s fields.

## Disable and delete

Disabling the plugin stops new post publishes. The published files stay on disk and keep working. The next sitemap Sneeze writes no longer lists the posts.

Removing the plugin’s data, or deleting the plugin, runs its uninstall step: it removes every file the CMS wrote (post pages, redirects, `posts.html` unless a Sneeze page owns it, `posts/index.json`, `posts/index.html`, `feed.xml`, and the tag and category pages and feeds). Sneeze keeps a backup of each one. Hand-made files in `posts/` are never removed. Sneeze then deletes the plugin’s options, which hold the posts. The Post and Posts templates and the CMS block types stay, since pages may use them.

## Host API used

The studio script `assets/cms.js` is a small loader that imports `assets/cms-app.js` with the plugin version in the URL. The studio serves plugin assets with an hour of browser caching and no version, so without this a browser could keep running the previous version’s script against the new workspace after an update. The editors come from the studio page itself: `window.Quill`, `window.CodeMirror`, and the studio’s own `editors.js` module for the Visual editors setting. The plugin API does not expose these, so the plugin finds `editors.js` next to the studio’s `admin.js`, and falls back to plain text boxes if it is not there.


Hand-made files in `posts/` are found with `listSiteFiles()` and read with `readSiteFile()`; the plugin never touches the site folder directly. Other calls: `writeSiteFile`, `removeSiteFile`, `refreshSiteFiles`, `compileDocument`, `audit` (with details), `media`, the media picker and upload in the studio, and the hooks `compile.context`, `compile.blocks`, `sitemap.urls`, `search.entries`, `llms.entries`, `publish.finished`, `scheduler.run`, `media.replaced`, and `deploy.files`.

When the host has them: `pageField`, `pageSettingsPanel`, `pageMeta`, `setPageMeta`, `pagesWithMeta`, `rebuildPages`, `renderFeed`, `reserveSlugPrefix`, the hooks `block.data`, `head.tags`, and `page.saved` (with `old_slug`), and the studio events `page`, `saved`, and `publish`. Without them the blocks are filled through `compile.blocks` and the feeds are written by the plugin.

## Tests

`php tests/run.php` checks the Markdown subset (including images), JSON mapping (including a single object), tag, category, and limit filtering, RSS and sitemap output, the `sitemap.urls` merge, date formats, reading time, tag slugs, older, newer, and related posts, template upgrades, the Latest posts, Tag list and Post archive data, the image details read back from compiled HTML, activity log changes, pinned ordering, series parts, and revision fields. It does not boot Sneeze.

`SNEEZE_DIR=/path/to/sneeze php tests/integration.php` boots the plugin inside a Sneeze checkout (Plugin API 5) with a throwaway SQLite database and site folder. It saves posts through the plugin routes, runs full publishes, and checks the post files, tag pages and feeds, redirects for old posts, scheduling through the scheduler hook, site search and llms.txt entries, the preview route, saving a body from the text editor (library images stored by their public path), revisions, pinned posts and series on the published pages, bulk actions, the trash and its 30-day purge, the deploy file set, the audit log, uninstall, and that no published file points at the studio. On a host with the API 5 additions it also checks page fields and listed pages, the three blocks and their republishing, article and feed tags, focal points and crops in post pages and the json, `renderFeed`, renames, and the activity log details; on an older host it checks the blocks through `compile.blocks`.
