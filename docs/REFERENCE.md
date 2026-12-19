# CMS reference

A Sneeze plugin for blog posts, a remote JSON cache, and static publish to `posts/`, `posts.html`, tag and category pages, feeds, and `sitemap.xml`. It is written for Plugin API 9 (manifest `"api": 9`, see [PLUGIN-API.md](https://github.com/Gaspware-dev/sneeze/blob/work/docs/PLUGIN-API.md)) and talks to the host only through `PluginApi`. Since 3.0 every post is a real Sneeze page of the plugin's own kind, `cms.post`.

## Install

Zip this directory so `plugin.json` sits at the archive root, then upload that zip from the studio Plugins screen.

You can also copy this directory to `sneeze/data/plugins/cms` and enable it there. The copy lives under `data/plugins`, so Update Sneeze leaves it in place.

The plugin needs PHP 8.2 or newer and a Sneeze that speaks Plugin API 9 (Sneeze `work` branch, 2.1.5 or newer). It has no Composer dependencies. Version 3.0.0 is the last one for API 6 hosts, 2.2.1 for API 5, and 1.3 the last one for API 1 hosts.

### Upgrading from 2.x

The first time 3.0 boots, it moves every post out of the plugin options into a Sneeze page under `posts/`, once:

- A post that was live keeps its address: its page slug is its file name (`posts/hello-world-2026-11-30-0937`) and is locked, so nobody can rename it.
- Drafts get a draft address (`posts/draft-{slug}`) until they first go live. Scheduled posts get Sneeze's own schedule (`publish_at`).
- Saved revisions go into the page's version history (`importCheckpoint()`), oldest first, with their date and author.
- Posts in the trash become archived pages and keep their 30 days.
- The old options are kept in `legacy_posts` as a backup. A post that cannot be moved stays in the old store, and the reason is in the activity log; the next boot tries again.
- Sneeze republishes the moved posts on its next scheduler run (or when you click **Publish posts**). Until then the files the CMS wrote earlier stay on the site, so nothing goes offline.

## Posts

Editors and admins both get the CMS workspace, listed under Content in the studio sidebar. A post has a title, slug, status, body, excerpt, featured image, author, categories, tags, series, a pin, publish date, and SEO fields.

Posts are Sneeze pages of the kind `cms.post` (`pageKind()`), under the reserved `posts/` prefix. The studio leaves them out of the Pages list, the page tree, bulk actions and the menu picker; link pickers still offer them. Sneeze publishes them like any page, so they get the page history, comments, review before publishing, redirects, the sitemap, site search and llms.txt for free. The post fields live on the page: the title, SEO title and description, social image, canonical URL and noindex are the page's own fields, and the rest (status, date, file name, excerpt, image, author, categories, tags, series, pin) is the plugin's page meta. The body is one **Post body** block (`cms-post-body`).

**Simple and Pro mode.** In Simple mode, opening a post anywhere in the studio opens it in the CMS post editor below. In Pro mode it opens in the studio canvas like a page, with every block available around the post body; the **Post** tab beside Blocks, Write and Code holds the post fields that are not page settings (excerpt, series, pin, author link) and a button back to the post editor. Publishing from the canvas works too: a draft published there goes live under its own file name with today's date.

**Dashboard.** The studio dashboard gets a **Posts** tile (published, with scheduled and drafts in the hint) and a panel with the drafts to finish, what is scheduled, and the newest posts.

### The post list

The Posts tab lists every post in a table with its status, categories and tags, and date. Filter it to Published, Scheduled, Drafts, Pinned, or Trash, and search titles, tags and series. Tick posts (or the box in the header for every post shown) to act on them together: **Publish**, **Unpublish**, **Pin** or **Unpin**, **Add a tag**, **Remove a tag**, **Add a category**, **Set the category**, **Put in a series**, or **Move to trash**. Publish and Unpublish also publish the post files, so the site follows straight away; the other actions only save, like editing a post, and **Publish posts** puts them on the site. A post with edits that were never saved shows **Unsaved edits**.

### The post editor

**New post**, or clicking a post, opens the post on a page of its own (the address ends in `#post-12`, so a reload comes back to it). The title and the body fill the middle; everything else is in the sidebar on the right: **Publishing** (status, publish date, pin, slug), **Categories, tags and series**, **Featured image** (with a thumbnail, Library, Upload, Remove), **Excerpt**, **Author**, **SEO and social** (a search result preview and length counters for the SEO title and meta description, the social image, canonical URL, and search engine visibility), and **Revisions**. **Save** stores the post; **Save and publish** sets it to Published, saves it, and publishes the post files. Ctrl+S or Cmd+S saves. **← All posts** goes back to the list.

**Autosave.** Edits that are not saved yet are kept in this browser a second after you stop typing, per post. Open the post again, even after closing the studio, and the editor offers to restore them. Saving clears them.

**History, comments and review.** A post is a page, so it has Sneeze's version history: every save checkpoints the page, and **Version history** in the sidebar opens the studio's history panel, where you compare and restore versions. **Comments** and **Review** open the studio's comment thread and review panel for the post. With review before publishing on (Settings), a post needs an admin's approval before it goes live, from the editor, the canvas or the scheduler. Restoring a version brings back the title, body and SEO fields; the post fields in page meta (tags, excerpt and so on) are not part of Sneeze's versions.

**posts.html as a page.** Under **Post design → Post list**, **Edit posts.html as a page** creates an ordinary page with the slug `posts` (a Posts list, Pagination and a Tag cloud) and opens it in the page editor, so you can add or rearrange blocks. While that page exists it publishes posts.html; tag, category and author pages still use the Posts template. Delete the page to go back.

**Writing.** The settings sidebar starts closed (the **Settings** button opens it; the choice is remembered). Empty excerpt, featured image and author fill themselves in; typing overrides. Type `/` on an empty line for a menu of blocks, paste a web address over selected text to link it, and use the date shortcuts (Now, Tomorrow, Next Monday). **Publish** warns about missing alt text, categories and over-long SEO fields, and lets you publish anyway.

**Focus mode and shortcuts.** **Focus** hides the studio around the editor (Esc leaves). The command palette (Ctrl/Cmd+K) has **New post** (Ctrl/Cmd+Alt+N), **Save and publish this post** (Ctrl/Cmd+Alt+P), **Focus mode** (Ctrl/Cmd+Alt+F) and **All posts**.

**Trash.** Deleting a post archives its page: it leaves the site straight away, and its address gets a redirect to `posts.html` (a Sneeze redirect, with a small static redirect page for hosts that only serve files). It stays in the Trash filter for 30 days, then its page is deleted for good. **Restore** brings it back as a draft at its old address. **Delete for good** and **Empty trash** do not wait.

### Pinned posts and series

A pinned post comes first on `posts.html`, the tag and category pages, `posts/index.json`, and **Latest posts** blocks, with a **Pinned** label on the default list. Feeds, the older and newer links, and related posts stay in date order.

Posts with the same **Series** name (case does not matter) form a series, ordered by publish date. Each post page in it gets a box that says **Part 2 of 4 in “Road trip”** and lists every part, and links to the previous and next part under the text. The text and labels are layout options under Post design. Templates get `{{post.series.label}}`, `{{post.series.part}}`, `{{post.series.total}}`, `{{#each post.series.parts}}` (`{{title}}`, `{{href}}`, `{{part}}`, `{{is_current}}`), `{{post.series.previous}}` and `{{post.series.next}}`; list items get `{{pinned}}`.

The body is written in the same text editor as the rest of the studio (Quill, mounted with `sneeze.editors.richText()`), and the code in Post design and the source field mapping use the studio’s code editor (CodeMirror, `sneeze.editors.code()`). Both follow the studio’s **Visual editors** setting: with it off, the body is a plain HTML box and code is edited in plain text boxes. Posts written in Markdown by earlier versions open in the text editor and are saved as HTML from then on.

### Writing

- **Images.** The media library's focal point and small and medium crops apply to the featured image on post pages, the server-rendered lists, and the blocks (Sneeze adds them when it compiles), and `posts/index.json` carries them too (`image_style`, `image_srcset`, `image_sources`) so the list `posts.html` redraws keeps them. The featured image's alt text comes from the library (`{{post.image_alt}}`). **Insert image** (or the image button in the editor toolbar) opens the studio media library and puts the image at the cursor. **Upload image**, or dropping or pasting image files into the body, uploads them with the studio upload queue, tags them `cms`, and inserts them. Images show in the editor straight away. The featured image has **Library** and **Upload** buttons, and the Open Graph image a **Library** button. The post stores the image’s public `uploads/…` path, so published pages never point at the studio.
- **Preview** shows the post as it is in the form, inside the real Post template with the saved layout options, the site header and footer, tags, and older, newer, and related posts. Nothing is saved or published.
- **Scheduling.** Set the status to Published and pick a future publish date. The post page gets that time as its Sneeze schedule (`publish_at`) and stays off the site (no file, not on `posts.html`, not in feeds, tag pages, or the sitemap) until then. Sneeze's scheduler publishes it: on the minute when a cron job calls Sneeze, otherwise the next time someone uses the studio. **Publish all** in the studio publishes every page, drafts included; the CMS takes draft and scheduled posts off the site again before the deploy runs.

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

**Tissue blocks (3.0).** The **tissue** group adds eleven blocks, all filled in at compile time and published as plain HTML with no script and no call to `/sneeze/`:

- **Posts list**: count (1–50), category, tag, order, and show image, excerpt, date and author. Variants: list, grid, cards. **Latest posts (compact)** is the same list preset to five linked titles.
- **Pagination**: previous and next and numbered links. A Posts list with *Split into pages* on makes the plugin publish `/blog/page/2/`, `/blog/page/3/` and so on as static files next to the page, and the Pagination block links to them. Pages no longer needed are removed.
- **Post field** (title, excerpt, featured image, date, modified date, author name, author bio, categories, tags, time to read at 200 words a minute, read more link) and **Previous / next post**, for a post's own blocks. They show nothing on a page that is not a post. The author bio comes from the post's `author_bio` or the matching Sneeze user's `bio`.
- **Categories list**, **Terms list** (tags, categories or authors), **Tag cloud** (weights as `tissue-cloud-1` to `-5`), **Archives** (by month or year), and **Archive / query title**, which names the term on a term page (or the term set in its own fields).
- **Table of contents**: built from the post's headings when it is published; the plugin gives those headings anchors even when the Design option is off.

A page that uses any of them is republished when posts are published, changed or deleted, the same way as the 2.2 blocks, which stay.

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

### Writing features

- **Heading anchors and table of contents.** Every `h2`–`h4` in a post gets an `id` and a link icon (Design: *Link icons on headings*). *Table of contents* adds a contents list before the text when a post has enough headings; `{{post.toc}}` (`text`, `href`, `level`) and `{{post.has_toc}}` are also available to templates.
- **Callouts, footnotes, galleries, embeds.** Written as plain paragraphs, so they work in the rich text editor: `[!note] text` (also `info`, `tip`, `warning`, `danger`) makes a callout; `[^1]` with a `[^1]: text` paragraph makes a footnote; a paragraph of two or more images is a gallery; a paragraph that is only a YouTube or Vimeo address becomes a responsive embed. The CSS is written next to the content, so published pages need nothing from the studio.
- **Reading progress bar.** Design option; a few lines of inline script, no files.
- **Link posts and notes.** *Post type* in the sidebar. Templates get `{{post.type}}`, `{{post.is_link}}`, `{{post.is_note}}` and `{{post.link}}`; `posts/index.json` items carry `type` and `link`.
- **Snippets and post templates.** Save selected text as a snippet and insert it from the toolbar; save the whole text as a template and start new posts from it (stored in the `snippets` option).
- **Duplicate.** In the post list and the editor; the copy is an unpublished draft.
- **Calendar.** Posts by day; drag a draft or scheduled post to another day to reschedule it. Live posts keep their date.
- **Writing helpers.** *Check the post* shows word count, reading time, a readability score, an eight-point SEO checklist and images without alt text. *Also check links* asks each external address (public hosts only, short timeout).

### Site and people

- **Co-authors and author pages.** *Co-authors* in the post sidebar. `{{post.author}}` lists everyone; `{{#each post.author_links}}` (`name`, `href`) and `{{post.authors}}` are there too. Turn on *A page and feed for each author* in Post design for `posts/author/{name}.html` and `.xml` (heading option *Posts by {name}*).
- **Languages.** When Sneeze has more than one language, each post gets a *Language* and *Translation of*. Sneeze writes the `hreflang` links and sitemap alternates; templates get `{{post.lang}}` and `{{#each post.translations}}` (`lang`, `title`, `href`).
- **Sitemap priority and canonical URL.** A priority from 0 to 1 per post is written to `sitemap.xml`; the canonical address was already a post field.
- **Password posts.** The text is encrypted in the page (AES-256-GCM, PBKDF2 key) and opens with the password in the visitor’s browser, which needs https. The post is `noindex`, left out of the sitemap, search, `llms.txt`, the JSON and the feed text. This is modest protection: anyone with the password, or enough time to guess it, can read it, and a block placed by hand in Pro mode shows the text as usual.
- **Draft links.** *Share a link* publishes a draft at `posts/preview-{token}.html` (noindex, off the lists and the sitemap) until you turn it off or the post goes live.
- **Import.** WordPress export (`.xml`), Markdown files with front matter (`title`, `date`, `slug`, `tags`, `categories`, `draft`, `excerpt`, `author`, `image`, `redirect_from`) and the JSON export. Published posts go live and the old WordPress or `redirect_from` addresses redirect to them.
- **Sneeze site import.** Sneeze's own site importer (WordPress export or Markdown under `posts/`, `blog/`, `_posts/`) offers each blog post to the `import.post` filter. Tissue stores it as a draft post (title, slug, body, date, author, excerpt, categories, tags; the first local image becomes the featured image), keeps library media paths and remote URLs as they are, and skips a slug that already exists. Hosts without the hook are unaffected.
- **Find orphan posts.** The Posts tab has a *Find orphan posts* panel that scans `posts/` for HTML files with no post (hand-made files, or files left by a deleted post). Each can be adopted as a post at the same address, deleted (Sneeze keeps a backup), or ignored. It also lists live posts whose file is missing and rebuilds them.
- **Export.** JSON, or a zip of Markdown files with front matter.

### Outside world

Everything here is optional and off by default. Accounts and keys are set on the **CMS Settings** page in the studio sidebar (secrets are stored encrypted and never shown again); the layout switches are in Post design. Calls out go through Sneeze's `http()` and only to webmention.io, Buttondown, and the Mastodon, Bluesky and Plausible servers you type in.

- **Share links.** Plain links for Mastodon, Bluesky, LinkedIn and email at the end of a post. No script.
- **Social image.** *Make a social image* draws a 1200×630 card with the post title (bundled DejaVu Sans Bold, see `assets/fonts/`), stores it in the media library and sets it as the post's social image.
- **Announce.** *Post to Mastodon* and *Post to Bluesky* in the editor post a title, link and up to four tags once you press the button; pressing again asks first. Nothing is posted automatically.
- **Newsletter.** A Buttondown sign-up form (posts straight to Buttondown, so it works without Sneeze) and *Email draft at Buttondown*, which makes a draft only; you send it there.
- **Comments.** Visitors post through a Sneeze form; comments wait in *Comments* (admins) and are written into the page when approved, so they stay on the site if Sneeze is removed. The form itself needs Sneeze running to take new comments, so published pages that have it reference the studio's form address.
- **Webmentions.** Receives through webmention.io (token in settings), refreshed hourly by the scheduler or with a button, and shown under the post. Sending webmentions to other sites is not possible: Sneeze's `http()` only reaches fixed hosts.
- **Podcast.** Posts with an audio file, length and episode number become items in `podcast.xml` with the iTunes tags (Post design: *Podcast feed*). Removing the option removes the file.
- **Analytics.** Adds the Plausible script to every page, and the Sneeze dashboard shows your most read posts for 30 days (needs a Plausible stats API key).

### Publishing

Each post is a Sneeze page, so Sneeze writes `posts/{file}.html` when it publishes the page. Publish posts republishes every live post page, takes drafts and scheduled posts off the site, then writes `posts/index.json`, `posts.html`, the `posts/index.html` redirect, `feed.xml`, and the tag and category pages and feeds, and rewrites `sitemap.xml`. Publishing the whole site or a single post page does the same.

The plugin does not own `sitemap.xml`. Sneeze lists the post pages itself; `posts.html` and the tag and category pages come from `generatedPages()` (Sneeze adds them to the sitemap, search, llms.txt, Publish all and deploys, and deletes them when they are no longer listed), the plugin adds hand-made files in `posts/` through the `sitemap.urls` filter and removes draft and scheduled post pages, so every sitemap Sneeze writes keeps the posts and leaves unpublished ones out.

Drafts and scheduled posts stay out of the built-in cache and out of the static files. When a post is deleted, set back to draft, or rescheduled, the next publish replaces its file with a small redirect to `posts.html`, so old links and bookmarks still land somewhere. A tag or category with no posts left gets the same redirect, and its feed is removed. The CMS keeps a list of every file it has written (the `written_paths` option), and only ever turns those into redirects.

Post pages are in Sneeze’s own site search (`search-index.json`) and in `llms.txt` like any page; the plugin moves them under a **Posts** heading through `llms.entries` and adds hand-made files through `search.entries`. Publish posts refreshes those files with `refreshSiteFiles()`, together with the sitemap.

`feed.xml` and the tag and category feeds are RSS rendered by Sneeze (`renderFeed()`), so other plugins can add entries through `feed.entries` (feed id `cms`, or `cms:posts/tag/{tag}.xml`).

Deploys (Sneeze’s FTP, SFTP, S3, and Netlify targets) send `posts.html` and the tag pages (generated pages), the JSON, the feeds and the redirects (declared with `declareOutput()`), and every file in `posts/` (the `deploy.files` filter). Replacing an image in the media library republishes the posts that show it. Publishing, saving, trashing, restoring and deleting posts, bulk actions, and saving the design are written to the activity log as `cms.*`, with a one-line summary and, for an edited post, the fields that changed (before and after).

## Remote sources

Only an admin sees Remote sources. A source is an `https` JSON URL on a public host (local and private addresses, redirects and answers over 2 MB are refused), a list path, an id path, and a field mapping. Sync now fetches that URL, upserts entries by external id, and copies matching entries onto bound blocks.

The plugin always keeps one source named Built-in posts. It can be renamed. It cannot be deleted, and its config does not change. Published posts are that source’s entries.

The CMS panel under the Write tab binds the selected block. A CMS list block chooses a source. Any other block chooses a source and an entry, and choosing an entry fills that block’s fields.

## Disable and delete

Disabling the plugin stops new post publishes. The published files stay on disk and keep working. The next sitemap Sneeze writes no longer lists the posts.

Removing the plugin’s data, or deleting the plugin, runs its uninstall step: it removes the files the CMS wrote itself (`posts.html` unless a Sneeze page owns it, `posts/index.json`, `posts/index.html`, `feed.xml`, and the tag and category pages and feeds). Sneeze keeps a backup of each one. Hand-made files in `posts/` are never removed. The post pages are Sneeze pages, so they stay: without the plugin they show up in the Pages list as ordinary pages and keep their published files. Delete them there if you no longer want them. The Post and Posts templates and the CMS block types stay, since pages may use them.

## Host API used

The studio script `assets/cms.js` is a small loader that imports `assets/cms-app.js` with the plugin version in the URL. The studio serves plugin assets with an hour of browser caching and no version, so without this a browser could keep running the previous version’s script against the new workspace after an update. The editors come from `sneeze.editors`, and the CMS falls back to plain text boxes when the studio has none.


Posts: `pageKind()`, `createPage()`/`updatePage()` with `kind`, `slug_locked`, `body_html` and `meta`, `pageBody()`, `importCheckpoint()`, `archivePage()`/`restorePage()`/`deletePage()`, `publish()`, `rebuildPages()`, `redirect()`/`removeRedirect()`, `renderBlocks()` (the post body in the Post template), `job()`/`queue()`, and the hooks `publish.before`, `publish.finished`, `scheduler.run`, `dashboard.counts`. Studio: `dashboardPanel()`, `sideTab()`, `sneeze.editors`, `sneeze.studio.setFocusMode()`, `registerCommand({bind: true})`, `openHistory()`, `openComments()`, `openReview()`, `openPage()`, and the studio events `route`, `page` and `focus`.

Block types ship in code: `registerBlockType()` stores them as `cms-<slug>` (read-only in the studio) and renders them at publish time with the same Mustache templates as before. A site that ran 3.0.0 keeps its blocks: the saved rows are adopted in place, so pages keep their ids. Tags and categories stay the posts' own fields and are mirrored into Sneeze's `tag` and `category` taxonomies, so a template can print `{{page.terms.tag}}`. The address of a post that is not live redirects to posts.html through `redirects.rules` (no stored rows). Structured data for posts and list pages is built with `jsonLd()`.

Hand-made files in `posts/` are found with `listSiteFiles()` and read with `readSiteFile()`; the plugin never touches the site folder directly. Other calls: `writeSiteFile`, `removeSiteFile`, `refreshSiteFiles`, `compileDocument`, `renderFeed`, `audit` (with details), `media`, the media picker and upload in the studio, `pageField`, `pageSettingsPanel`, `pageMeta`, `setPageMeta`, `pagesWithMeta`, and the hooks `compile.context`, `compile.blocks`, `block.data`, `head.tags`, `page.saved`, `sitemap.urls`, `search.entries`, `llms.entries`, `media.replaced`, and `deploy.files`.

## Tests

`php tests/run.php` checks the Markdown subset (including images), JSON mapping (including a single object), tag, category, and limit filtering, RSS and sitemap output, the `sitemap.urls` merge, date formats, reading time, tag slugs, older, newer, and related posts, template upgrades, the Latest posts, Tag list and Post archive data, the image details read back from compiled HTML, activity log changes, pinned ordering, series parts, and revision fields. It does not boot Sneeze.

`SNEEZE_DIR=/path/to/sneeze php tests/integration.php` boots the plugin inside a Sneeze checkout (Plugin API 5) with a throwaway SQLite database and site folder. It saves posts through the plugin routes, runs full publishes, and checks the post files, tag pages and feeds, redirects for old posts, scheduling through the scheduler hook, site search and llms.txt entries, the preview route, saving a body from the text editor (library images stored by their public path), revisions, pinned posts and series on the published pages, bulk actions, the trash and its 30-day purge, the deploy file set, the audit log, uninstall, and that no published file points at the studio. On a host with the API 5 additions it also checks page fields and listed pages, the three blocks and their republishing, article and feed tags, focal points and crops in post pages and the json, `renderFeed`, renames, and the activity log details; on an older host it checks the blocks through `compile.blocks`.
