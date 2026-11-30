# CMS

A Sneeze plugin for Markdown posts, a remote JSON cache, and static publish to `posts/`, `feed.xml`, and `sitemap.xml`. It uses plugin API version 1 and talks to the host only through `PluginApi`.

## Install

Zip this directory so `plugin.json` sits at the archive root, then upload that zip from the studio Plugins screen.

You can also copy this directory to `sneeze/data/plugins/cms` and enable it there. The copy lives under `data/plugins`, so Update Sneeze leaves it in place.

The plugin needs PHP 8.2 or newer. It has no Composer dependencies.

## Posts

Editors and admins both get the CMS workspace. A post has a title, slug, status, Markdown body, excerpt, featured image, author, categories, tags, publish time, and SEO fields. Saving turns the Markdown into HTML and stores the post in this plugin’s options.

The Library has two templates, Post and Posts. Post is the layout for every `posts/{slug}.html` file. Posts is the layout for `posts/index.html`. Edit a template, then publish, and every published file of that kind is rewritten from it.

Publish posts writes one `posts/{slug}.html` file for each published post, then `posts/index.html`, `feed.xml`, and `sitemap.xml`. Publishing the whole site does that same write. Publishing a single page does too, after the host has written its pages-only sitemap.

Drafts stay out of the built-in cache and out of the static files. Renaming or deleting a post leaves the previous HTML file in place.

## Remote sources

Only an admin sees Remote sources. A source is an `http` or `https` JSON URL, a list path, an id path, and a field mapping. Sync now fetches that URL, upserts entries by external id, and copies matching entries onto bound blocks.

The plugin always keeps one source named Built-in posts. It can be renamed. It cannot be deleted, and its config does not change. Published posts are that source’s entries.

The CMS side tab binds the selected block. A CMS list block chooses a source. Any other block chooses a source and an entry, and choosing an entry fills that block’s fields.

## Disable and delete

Disabling the plugin stops new post publishes. The last HTML, feed, and sitemap stay on disk. Deleting the plugin in the studio deletes its `plugin_options`.

## Tests

`php tests/run.php` checks the Markdown subset, JSON mapping (including a single object), tag, category, and limit filtering, and RSS and sitemap output for two posts. It does not boot Sneeze.
