<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="assets/img/logo-dark.svg">
    <img src="assets/img/logo-light.svg" alt="Tissue" width="320">
  </picture>
</p>

**A complete blog for your Sneeze site, with no code and no extra service.**
Write in the studio, hit publish, and get plain static HTML you can host anywhere. Delete `/sneeze/` tomorrow and your blog still works.

Tissue 3.0 turns every post into a real Sneeze page, so you get Sneeze's version history, review, comments and redirects out of the box.

## Why Tissue

- **Write, don't configure.** A focused post editor with live preview, autosave, a collapsible sidebar and focus mode. Simple mode for writers, the full studio canvas in Pro mode.
- **Own your site.** Everything published is static: posts, `posts.html`, tag and category pages, feeds, sitemap. Nothing calls back to the studio.
- **Grow without plugins on plugins.** Table of contents, galleries, co-authors, translations, import, podcast feed and optional social, newsletter and comments are built in.
- **Safe to adopt.** Existing posts, trash and revisions move into pages on first load, every post keeps its address, and the old data is kept as a backup.

## Highlights

**Writing**
- Heading anchors and table of contents, callouts, footnotes, galleries, video embeds, reading progress bar
- Link posts and notes, snippets, post templates, duplicate
- Writing helpers: word count, readability, SEO checklist, missing alt text, link check
- Calendar with drag to reschedule; scheduled posts publish on Sneeze's own schedule

**Organise**
- Categories, tags, series and pinned posts
- Sortable post list with filters, a Needs attention view, bulk actions and Undo instead of confirm dialogs
- Dashboard panel with drafts, scheduled and newest posts

**Site and people**
- Co-authors with author pages and feeds
- Post languages and translations, sitemap priority
- Password posts and shareable draft links
- Import from WordPress, Markdown and JSON (with redirects); export as JSON or Markdown
- Takes blog posts from Sneeze's own site importer as drafts

**Design blocks** (plain static HTML)
- Posts list (list, grid, cards), Latest posts, Pagination, Post field, Previous/next post
- Categories, Terms, Tag cloud, Archives, Table of contents

**Outside world** (all optional, off by default)
- Share links, social images, announce on Mastodon and Bluesky
- Buttondown sign-up form and email drafts
- Comments with moderation, webmentions
- Podcast feed with iTunes tags, Plausible script and most-read posts

**Studio polish**
- Dark mode that follows the theme, CMS Settings page for integrations
- Keyboard and screen reader support

## Requirements

- Sneeze with **Plugin API 9** (the `work` branch, 2.1.5 or newer)
- PHP 8.2 or newer, no Composer dependencies

Older hosts: 3.0.0 (API 6 only) and 3.0.1-rc.1 (API 7) are the last for those hosts; 3.0.0 is the last release for API 6, 2.2.1 for API 5, 1.3 for API 1.

## Install

1. Download the zip from the latest [release](https://github.com/Gaspware-dev/Tissue/releases) (`plugin.json` at the archive root).
2. In the studio, open **Plugins**, upload the zip and enable it.
3. Open **CMS** under Content and write your first post.

Or copy this directory to `sneeze/data/plugins/cms`; Update Sneeze leaves it in place.

**Upgrading from 2.x:** update Sneeze first, then the plugin. Uninstalling the plugin keeps your post pages.

## Docs

Full reference (post list, editor, files, templates, blocks, remote sources, host API, tests): [docs/REFERENCE.md](docs/REFERENCE.md).
