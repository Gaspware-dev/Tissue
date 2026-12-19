<?php

declare(strict_types=1);

require_once __DIR__ . '/src/CmsMarkdown.php';
require_once __DIR__ . '/src/CmsSettings.php';
require_once __DIR__ . '/src/CmsStore.php';
require_once __DIR__ . '/src/CmsSync.php';
require_once __DIR__ . '/src/CmsPublish.php';
require_once __DIR__ . '/src/CmsDesign.php';
require_once __DIR__ . '/src/CmsLegacyTemplates.php';
require_once __DIR__ . '/src/CmsScan.php';
require_once __DIR__ . '/src/CmsTissueBlocks.php';
require_once __DIR__ . '/src/CmsTissueBlockDefs.php';
require_once __DIR__ . '/src/CmsBlockTypes.php';
require_once __DIR__ . '/src/CmsBlocks.php';
require_once __DIR__ . '/src/CmsContent.php';
require_once __DIR__ . '/src/CmsImport.php';
require_once __DIR__ . '/src/CmsOutside.php';
require_once __DIR__ . '/src/CmsPodcast.php';
require_once __DIR__ . '/src/CmsOutsideTrait.php';
require_once __DIR__ . '/src/CmsOrphansTrait.php';
require_once __DIR__ . '/src/CmsPosts.php';
require_once __DIR__ . '/src/CmsPreflight.php';
require_once __DIR__ . '/src/CmsMigrate.php';

class CmsPlugin implements SneezePlugin, SneezePluginLifecycle
{
    use CmsOutsideFeatures;
    use CmsOrphanFeatures;

    /** Option that lists every site file the CMS has written, relative to the site root. */
    private const WRITTEN_PATHS = 'written_paths';

    /** Characters of post text posts/index.json carries for search. */
    private const SEARCH_TEXT_CHARS = 2000;

    public function boot(PluginApi $api): void
    {
        $store = new CmsStore($api);
        $store->ensureBuiltin();
        $this->ensureTemplate($api);
        $this->registerBlockTypes($api);
        CmsPosts::register($api, $this->postTemplateId($api));
        $this->registerRoutes($api);
        $this->registerPostKind($api);
        $this->registerNavDestinations($api);
        $this->registerOutside($api);
        $this->registerPreflight($api);
        $this->registerGenerated($api);
        $this->backfillTerms($api);
        $this->dropStoredRedirects($api);
        $api->filter('redirects.rules', fn (mixed $value): mixed => $this->retiredPostRedirects($api, $value));

        $api->filter('compile.blocks', function (mixed $value, array $context) use ($api): mixed {
            unset($context);
            if (!is_array($value)) {
                return $value;
            }
            $value = CmsSync::overlay($value, (new CmsStore($api))->entries());
            return $value;
        });

        // Sneeze's site importer offers each blog post here (hosts without the hook never call it).
        $api->filter('import.post', function (mixed $value, array $context) use ($api): mixed {
            return $this->importPostFromSite($api, $value, $context);
        });

        $api->filter('compile.context', function (mixed $value, array $context) use ($api): mixed {
            if (!is_array($value)) {
                return $value;
            }
            return $this->augmentCompileContext($api, $value, is_array($context['page'] ?? null) ? $context['page'] : []);
        });

        $api->filter('sitemap.urls', function (mixed $value, array $context) use ($api): mixed {
            unset($context);
            if (!is_array($value)) {
                return $value;
            }
            return CmsPublish::mergeSitemapUrls($this->withoutHiddenPosts($api, $value), $this->postSitemapUrls($api));
        });

        $api->on('publish.finished', function (array $context) use ($api): void {
            // rebuildPages() reports scope "pages"; those pages only show posts, so nothing to do.
            $scope = (string) ($context['scope'] ?? '');
            if ($this->syncing || ($scope !== 'all' && $scope !== 'page')) {
                return;
            }
            try {
                $this->onPublishFinished($api, $scope, $context);
            } finally {
                // Pages 2, 3... of a Posts list follow whatever was just published.
                $this->publishPaginated($api);
                $this->republishPostsPage($api);
            }
        });

        // Deploys send only what core knows about unless plugins add their files.
        $api->filter('deploy.files', function (mixed $value, array $context) use ($api): mixed {
            unset($context);
            if (!is_array($value)) {
                return $value;
            }
            return array_values(array_unique(array_merge($value, $this->deployPaths($api))));
        });

        // A replaced image keeps its path, so posts that show it need publishing again.
        $api->on('media.replaced', function (array $context) use ($api): void {
            $path = (string) ($context['path'] ?? '');
            if ($path !== '' && $this->postsUseMedia($api, $path)) {
                $this->syncPublication($api);
            }
        });

        // Sneeze's scheduler publishes scheduled posts (they are pages with publish_at) and fires
        // publish.finished for them. A post it takes down fires scheduler.unpublished instead.
        $onScheduled = function (array $context) use ($api): void {
            if (in_array((int) ($context['page_id'] ?? 0), $this->postIds($api), true)) {
                $this->resetCaches();
                $this->syncPublication($api);
            }
        };
        $api->on('scheduler.published', $onScheduled);
        $api->on('scheduler.unpublished', $onScheduled);
        $api->on('scheduler.run', function () use ($api): void {
            $this->resetCaches();
            $this->purgeExpiredTrash($api, new CmsStore($api));
        });

        // Posts in Sneeze's site search (the Search block) and in llms.txt.
        $api->filter('search.entries', function (mixed $value, array $context) use ($api): mixed {
            unset($context);
            return is_array($value) ? array_merge($value, $this->searchEntries($api)) : $value;
        });
        $api->filter('llms.entries', function (mixed $value, array $context) use ($api): mixed {
            unset($context);
            return is_array($value) ? array_merge($this->postsSection($api, $value), $this->llmsEntries($api)) : $value;
        });

        $api->workspace([
            'id' => 'cms',
            'label' => 'CMS',
            'html' => $this->workspaceHtml(),
            'script' => 'assets/cms.js',
            'style' => 'assets/cms.css',
            'section' => 'content',
            'order' => 10,
        ]);
        $api->workspace([
            'id' => 'cms-settings',
            'label' => 'CMS Settings',
            'admin' => true,
            'html' => '<div id="cms-settings" class="cms-settings"><p class="muted">Loading…</p></div>',
            'script' => 'assets/cms-settings.js',
            'style' => 'assets/cms.css',
            'section' => 'site',
            'order' => 20,
        ]);
        $api->writePanel([
            'id' => 'bind',
            'label' => 'CMS',
            'html' => $this->bindHtml(),
            'script' => 'assets/cms.js',
            'style' => 'assets/cms.css',
        ]);
        $this->registerExtended($api);
    }

    /** Page fields, the page settings panel, the posts/ prefix, and the hooks of the newer API 5. */
    private function registerExtended(PluginApi $api): void
    {
        $api->pageField(['key' => 'list_as_post', 'label' => 'List on posts.html', 'type' => 'checkbox', 'help' => 'Show this page with the posts: on posts.html, in the feeds, and on tag and category pages.']);
        $api->pageField(['key' => 'author', 'label' => 'Post author', 'type' => 'text']);
        $api->pageField(['key' => 'post_date', 'label' => 'Post date', 'type' => 'date', 'help' => 'Shown and sorted by. Empty uses the date the page was published.']);
        $api->pageField(['key' => 'category', 'label' => 'Post category', 'type' => 'text', 'help' => 'Separate several with commas.']);
        $api->pageField(['key' => 'tags', 'label' => 'Post tags', 'type' => 'text', 'help' => 'Separate with commas.']);
        $api->pageField(['key' => 'image', 'label' => 'Post image', 'type' => 'image', 'help' => 'Shown in post lists, and used as the social (Open Graph) image when SEO & social has none.']);
        $api->pageSettingsPanel([
            'id' => 'post',
            'label' => 'CMS',
            'html' => $this->pagePanelHtml(),
            'script' => 'assets/cms.js',
            'style' => 'assets/cms.css',
        ]);

        // Post files, tag pages and feeds live under posts/, so pages cannot be created there.
        try {
            $api->reserveSlugPrefix(CmsPublish::POSTS_PREFIX);
        } catch (Throwable) {
            // Another plugin owns it. Publishing still works; the CMS just cannot keep pages out.
        }

        // A post that is gone has no terms left.
        $api->on('page.deleted', function (array $context) use ($api): void {
            $id = (int) ($context['page_id'] ?? 0);
            if ($id > 0) {
                $this->syncTerms($api, $id, true);
            }
        });

        $api->filter('head.tags', function (mixed $value, array $context) use ($api): mixed {
            if (!is_array($value)) {
                return $value;
            }
            return $this->headTags($api, $value, is_array($context['meta'] ?? null) ? $context['meta'] : []);
        });

        $api->on('page.saved', function (array $context) use ($api): void {
            $id = (int) ($context['page_id'] ?? 0);
            if ($id < 1) {
                return;
            }
            $this->resetCaches();
            $this->markDynamicPage($api, $id);
            $this->syncTerms($api, $id);
            $old = $context['old_slug'] ?? null;
            $slug = (string) ($context['slug'] ?? '');
            if (!is_string($old) || $old === '' || $old === $slug) {
                return;
            }
            $listed = !empty($api->pageMeta($id)['list_as_post']);
            if ($listed || $old === 'posts' || $slug === 'posts') {
                $api->audit('page_renamed', $slug, [
                    'label' => $listed
                        ? 'Page listed on posts.html moved from ' . $old . ' to ' . $slug . '; the list follows on its next publish'
                        : ($old === 'posts' ? 'posts.html is written by the CMS again on the next publish' : 'posts.html now comes from the page ' . $slug),
                    'changes' => ['slug' => [$old, $slug]],
                ]);
            }
        });

        // Pages saved before this version have never been checked for post blocks.
        if ((int) $api->option('dynamic_scan', 0) < 1) {
            foreach ($api->pages() as $page) {
                if (is_array($page) && (int) ($page['id'] ?? 0) > 0) {
                    $this->markDynamicPage($api, (int) $page['id']);
                }
            }
            $api->setOption('dynamic_scan', 1);
        }
    }

    /** Pages with post blocks the last syncPublication() republished. */
    private int $republished = 0;

    /** True while the CMS publishes posts itself, so its own publish.finished listener stays out. */
    private bool $syncing = false;

    /**
     * Posts are cms.post pages: move old posts over once, name a post's file when it first goes
     * live, and give the canvas (Pro mode) a CMS tab and the dashboard a posts tile and panel.
     */
    /** Offers the blog index under Settings > Navigation > "Add plugin link" . */
    private function registerNavDestinations(PluginApi $api): void
    {
        foreach (CmsPublish::navDestinations() as $destination) {
            try {
                $api->navDestination($destination);
            } catch (Throwable) {
                // A host that rejects it still gets a working blog; only the menu entry is missing.
            }
        }
    }

    private function registerPostKind(PluginApi $api): void
    {
        $store = new CmsStore($api);
        if (CmsMigrate::needed($api)) {
            try {
                $moved = CmsMigrate::run($api, $store, $this->bodyTypeId($api), $this->postTemplateId($api));
                if ($moved > 0) {
                    // Sneeze publishes the moved posts on its next scheduler run (or Publish posts).
                    $api->queue('sync_posts', [], ['max_attempts' => 3]);
                }
            } catch (Throwable $e) {
                $api->setOption('migration_errors', [$e->getMessage()]);
            }
            CmsStore::forgetPages();
        }

        $api->job('sync_posts', function () use ($api): void {
            $this->resetCaches();
            $this->syncPublication($api);
        });

        // A post gets its file name the first time it goes live, whoever publishes it: the post
        // editor, the canvas, Publish all, or the scheduler.
        $api->on('publish.before', function (array $context) use ($api): void {
            if ((string) ($context['page_kind'] ?? '') === CmsPosts::KIND) {
                $this->nameLivePost($api, (int) ($context['page_id'] ?? 0));
            }
        });

        $api->filter('dashboard.counts', function (mixed $value, array $context) use ($api): mixed {
            unset($context);
            if (!is_array($value)) {
                return $value;
            }
            $posts = (new CmsStore($api))->posts();
            $live = count($this->publishedPosts($posts));
            $scheduled = count(array_filter($posts, static fn (array $p): bool => $p['status'] === 'published' && CmsPublish::isScheduled($p)));
            $drafts = count(array_filter($posts, static fn (array $p): bool => $p['status'] !== 'published'));
            $value['cms_posts'] = [
                'label' => 'Posts',
                'value' => $live,
                'hint' => implode(', ', array_filter([
                    $scheduled > 0 ? $scheduled . ' scheduled' : '',
                    $drafts > 0 ? $drafts . ' ' . ($drafts === 1 ? 'draft' : 'drafts') : '',
                ])),
            ];
            return $value;
        });

        $api->dashboardPanel([
            'id' => 'posts',
            'label' => 'Posts',
            'html' => '<div class="cms-dash" data-cms-dashboard><p class="muted">Loading posts…</p></div>',
            'script' => 'assets/cms.js',
            'style' => 'assets/cms.css',
            'order' => 10,
        ]);

        // Pro mode opens posts in the canvas; this tab holds the post settings there.
        $api->sideTab([
            'id' => 'post',
            'label' => 'Post',
            'html' => '<div class="cms-sidetab" data-cms-sidetab><p class="muted">Open a post to see its settings.</p></div>',
            'script' => 'assets/cms.js',
            'style' => 'assets/cms.css',
        ]);
    }

    /**
     * Posts someone published by hand in the canvas while the CMS had them as drafts or scheduled:
     * they are live now, so they get today's date and their file name, and are written there.
     *
     * @param list<int> $ids
     */
    private function goLive(PluginApi $api, array $ids): void
    {
        $this->syncing = true;
        try {
            foreach ($ids as $id) {
                $post = (new CmsStore($api))->pages()->find($id);
                if ($post === null || ($post['status'] === 'published' && !CmsPublish::isScheduled($post))) {
                    continue;
                }
                $api->updatePage($id, ['publish_at' => null, 'meta' => ['status' => 'published', 'published_at' => date('Y-m-d H:i:s')]]);
                $this->resetCaches();
                // publish.before names the file; the draft address it had is not kept.
                $api->publish($id, 'delete');
            }
        } finally {
            $this->syncing = false;
            $this->resetCaches();
        }
    }

    /** @return int the Post template's id, or 0 */
    private function postTemplateId(PluginApi $api): int
    {
        return (int) ($this->templateBySlug($api, 'post')['id'] ?? 0);
    }

    private function bodyTypeId(PluginApi $api): int
    {
        foreach ($api->blockTypes() as $type) {
            if (($type['slug'] ?? '') === CmsPosts::BODY_BLOCK) {
                return (int) $type['id'];
            }
        }
        return 0;
    }

    /** @return list<int> page ids of every post, in the trash or not */
    private function postIds(PluginApi $api): array
    {
        $store = new CmsStore($api);
        return array_map(static fn (array $p): int => (int) $p['id'], [...$store->posts(), ...$store->trash()]);
    }

    /**
     * Before a post page is published: fix its address as posts/{title}-{date} if it has none yet,
     * and mark the post published (it may come from the canvas or the scheduler).
     */
    private function nameLivePost(PluginApi $api, int $id): void
    {
        $store = new CmsStore($api);
        $post = $store->pages()->find($id);
        if ($post === null) {
            return;
        }
        // Publish all also publishes drafts and posts waiting for their date. Those keep their
        // draft address and are taken off the site again when the publish finishes.
        if ($post['status'] !== 'published' || CmsPublish::isScheduled($post)) {
            return;
        }
        $data = [];
        $meta = [];
        if (trim((string) ($post['published_at'] ?? '')) === '') {
            $meta['published_at'] = $post['published_at'] = date('Y-m-d H:i:s');
        }
        if (!$post['slug_locked']) {
            $file = trim((string) ($post['file'] ?? ''));
            if ($file === '') {
                $taken = [];
                foreach ([...$store->posts(), ...$store->trash()] as $other) {
                    if ((int) $other['id'] !== $id && CmsPublish::postFile($other) !== '') {
                        $taken[] = CmsPublish::postFile($other);
                    }
                }
                $file = CmsPublish::newPostFile((string) $post['title'], (string) $post['published_at'], $taken);
            }
            $slug = $store->pages()->freeSlug(CmsPublish::POSTS_PREFIX . $file, $id);
            $meta['file'] = substr($slug, strlen(CmsPublish::POSTS_PREFIX));
            $data = ['kind' => CmsPosts::KIND, 'slug' => $slug, 'slug_locked' => true];
        }
        if ($post['share_token'] !== '') {
            // The preview address goes away with the draft; the post is public now.
            $meta['share_token'] = null;
            $data['noindex'] = $post['private'] || str_contains((string) $post['robots'], 'noindex');
        }
        if ($data === [] && $meta === []) {
            return;
        }
        $data['meta'] = $meta;
        $api->updatePage($id, $data);
        $this->resetCaches();
    }

    /**
     * Make the pages match the posts: live posts published (all of them republished, since their
     * older, newer and related links move), drafts and posts waiting for their date off the site
     * with a redirect at an address they had, then posts.html, the json, feeds and tag pages.
     *
     * @param list<int> $justPublished posts Sneeze has just published, not to publish again
     * @return list<array<string, mixed>> the live posts
     */
    private function syncPublication(PluginApi $api, array $justPublished = []): array
    {
        if ($this->syncing) {
            return [];
        }
        $this->syncing = true;
        $warned = count($this->warnings);
        try {
            $store = new CmsStore($api);
            $this->resetCaches();
            $rebuild = [];
            foreach ($store->posts() as $post) {
                $id = (int) $post['id'];
                $live = $post['status'] === 'published' && !CmsPublish::isScheduled($post);
                $onSite = $post['page_status'] === 'published';
                if ($live) {
                    if (in_array($id, $justPublished, true)) {
                        continue;
                    }
                    if ($onSite) {
                        $rebuild[] = $id;
                        continue;
                    }
                    try {
                        $api->publish($id);
                    } catch (Throwable $e) {
                        $this->warnings[] = '“' . $post['title'] . '” was not published: ' . $e->getMessage();
                    }
                    continue;
                }
                if ($onSite && $post['share_token'] === '') {
                    $store->pages()->unpublish($id);
                }
                // Publishing clears a page's schedule, so a post waiting for its date gets it back.
                $stamp = CmsPublish::timestamp($post['published_at'] ?? null);
                if ($post['status'] === 'published' && $stamp !== null && ($post['page_publish_at'] === null || $onSite)) {
                    $api->updatePage($id, ['publish_at' => gmdate('Y-m-d H:i:s', $stamp)]);
                }
            }
            if ($rebuild !== []) {
                try {
                    $api->rebuildPages(['ids' => $rebuild]);
                } catch (Throwable $e) {
                    $this->warnings[] = 'Posts were not republished: ' . $e->getMessage();
                }
            }
            $this->resetCaches();
            $this->syncBuiltinEntries($api);
            $this->publishStatic($api);
            $api->refreshSiteFiles();
            $this->republished = $this->rebuildDynamicPages($api);
            $this->publishPaginated($api);
            return $this->publishedPosts($store->posts());
        } finally {
            $this->syncing = false;
            foreach (array_slice($this->warnings, $warned) as $warning) {
                $api->log('warning', $warning);
            }
        }
    }

    /**
     * redirects.rules: a post that was live and is not now sends its old address to posts.html.
     * Nothing is stored: when the post goes live again its page takes the address back.
     *
     * @param mixed $rules
     * @return mixed
     */
    private function retiredPostRedirects(PluginApi $api, mixed $rules): mixed
    {
        if (!is_array($rules)) {
            return $rules;
        }
        $store = new CmsStore($api);
        $gone = [...$store->trash()];
        foreach ($store->posts() as $post) {
            if ($post['status'] !== 'published' || CmsPublish::isScheduled($post)) {
                $gone[] = $post;
            }
        }
        foreach ($gone as $post) {
            $file = trim((string) ($post['file'] ?? ''));
            if ($file !== '' && !empty($post['slug_locked'])) {
                $rules[] = ['from' => '/' . CmsPublish::POSTS_PREFIX . $file, 'to' => '/' . CmsPublish::INDEX_PATH, 'status' => 302];
            }
        }
        return $rules;
    }

    /** Remove the redirect rows earlier versions stored for retired posts; redirects.rules does that now. */
    private function dropStoredRedirects(PluginApi $api): void
    {
        if ($api->option('redirects_api7') === true) {
            return;
        }
        $store = new CmsStore($api);
        foreach ([...$store->posts(), ...$store->trash()] as $post) {
            if ((int) $post['redirect_id'] > 0) {
                try {
                    $api->removeRedirect((int) $post['redirect_id']);
                } catch (Throwable) {
                    // Already gone.
                }
                $api->setPageMeta((int) $post['id'], 'redirect_id', null);
            }
        }
        $api->setOption('redirects_api7', true);
    }

    /**
     * llms.txt: core lists post pages with the other pages; move them under "Posts".
     *
     * @param list<mixed> $entries
     * @return list<mixed>
     */
    private function postsSection(PluginApi $api, array $entries): array
    {
        $urls = [];
        foreach ($this->publishedPosts((new CmsStore($api))->posts()) as $post) {
            $urls[$api->publicPath(CmsPublish::postPath($post))] = true;
        }
        foreach ($entries as $i => $entry) {
            if (is_array($entry) && isset($urls[(string) ($entry['url'] ?? '')])) {
                $entries[$i]['section'] = 'Posts';
            }
        }
        return $entries;
    }

    /**
     * Core's sitemap lists every page that is not archived, drafts too. Drafts and posts waiting
     * for their date stay out.
     *
     * @param list<mixed> $entries
     * @return list<mixed>
     */
    private function withoutHiddenPosts(PluginApi $api, array $entries): array
    {
        $hidden = [];
        $priority = [];
        foreach ((new CmsStore($api))->posts() as $post) {
            if ($post['status'] !== 'published' || CmsPublish::isScheduled($post) || !empty($post['private'])) {
                $hidden[] = $api->pagePath($post['page_slug']);
            } elseif ($post['priority'] !== '') {
                $priority[$api->pagePath($post['page_slug'])] = (float) $post['priority'];
            }
        }
        if ($priority !== []) {
            foreach ($entries as $i => $entry) {
                $loc = is_array($entry) ? (string) ($entry['loc'] ?? '') : '';
                foreach ($priority as $path => $value) {
                    if ($path !== '' && str_ends_with($loc, $path)) {
                        $entries[$i]['priority'] = $value;
                    }
                }
            }
        }
        if ($hidden === []) {
            return $entries;
        }
        return array_values(array_filter($entries, static function (mixed $entry) use ($hidden): bool {
            $loc = is_array($entry) ? (string) ($entry['loc'] ?? '') : '';
            foreach ($hidden as $path) {
                if ($path !== '' && str_ends_with($loc, $path)) {
                    return false;
                }
            }
            return true;
        }));
    }

    /** The external id of a post in the built-in source: old posts keep theirs, so bindings hold. */
    private static function externalId(array $post): string
    {
        $legacy = (int) ($post['legacy_id'] ?? 0);
        return $legacy > 0 ? (string) $legacy : 'p' . (int) ($post['id'] ?? 0);
    }

    /** @param array<string, mixed> $context */
    private function onPublishFinished(PluginApi $api, string $scope, array $context): void
    {
        $ids = array_map('intval', (array) ($context['page_ids'] ?? []));
        $wasListed = array_map('intval', (array) $api->option('listed_page_ids', []));
        $this->resetCaches();
        if ($scope === 'all') {
            // Publish all publishes every page, drafts too: put draft and scheduled posts back.
            $this->syncPublication($api, $ids);
            return;
        }
        $postIds = array_values(array_intersect($ids, $this->postIds($api)));
        if ($postIds !== []) {
            // A post was published from the canvas (Pro mode) or by the scheduler: a draft
            // published by hand goes live now, under its own file name. Then the other posts'
            // older, newer and related links, the lists and the feeds follow.
            $this->goLive($api, $postIds);
            $this->syncPublication($api, $postIds);
            return;
        }
        $this->publishStatic($api);
        // A page listed on posts.html changed, so pages with Latest posts and the like follow.
        if ($scope === 'page' && array_intersect($ids, array_merge($wasListed, $this->listedPageIds($api))) !== []) {
            $this->rebuildDynamicPages($api, $ids);
        }
    }

    /** Remember on the page whether it shows posts, so publishing posts can republish it. */
    /**
     * Tags and categories are the pages' "tags" and "category" fields. They are mirrored into
     * Sneeze's taxonomies (API 7), so a template can print {{page.terms.tag}} or
     * {{page.terms.category}} on any page that has them.
     */
    private function syncTerms(PluginApi $api, int $id, bool $clear = false): void
    {
        try {
            $meta = $clear ? [] : $api->pageMeta($id);
            $api->taxonomy('tag')->assign($id, CmsStore::stringList((string) ($meta['tags'] ?? '')));
            $api->taxonomy('category')->assign($id, CmsStore::stringList((string) ($meta['category'] ?? '')));
        } catch (Throwable $e) {
            $api->log('warning', 'Tags of page ' . $id . ' were not saved as terms: ' . $e->getMessage());
        }
    }

    /** Mirror the terms of pages saved before API 7, once. */
    private function backfillTerms(PluginApi $api): void
    {
        if ($api->option('terms_api7') === true) {
            return;
        }
        foreach (array_unique([...$this->postIds($api), ...$this->listedPageIds($api)]) as $id) {
            $this->syncTerms($api, (int) $id);
        }
        $api->setOption('terms_api7', true);
    }

    private function markDynamicPage(PluginApi $api, int $id): void
    {
        try {
            $page = $api->page($id);
        } catch (Throwable) {
            return;
        }
        $shows = CmsBlocks::treeShowsPosts(is_array($page['blocks'] ?? null) ? $page['blocks'] : []);
        if (($page['kind'] ?? 'page') === 'global') {
            // Global sections are on every page, so they are kept in an option instead.
            $globals = array_values(array_diff(array_map('intval', (array) $api->option('global_shows_posts', [])), [$id]));
            if ($shows) {
                $globals[] = $id;
            }
            if ($globals !== array_map('intval', (array) $api->option('global_shows_posts', []))) {
                $api->setOption('global_shows_posts', $globals);
            }
            return;
        }
        $had = !empty($api->pageMeta($id)['shows_posts']);
        if ($had !== $shows) {
            $api->setPageMeta($id, 'shows_posts', $shows ? true : null);
        }
    }

    /**
     * Republish the pages that show posts (Latest posts, Tag list, Archive, CMS list), or every
     * page when a global section shows them. Pages in $skip were just published.
     *
     * @param list<int> $skip
     * @return int pages republished
     */
    private function rebuildDynamicPages(PluginApi $api, array $skip = []): int
    {
        if ($this->rebuilding) {
            return 0;
        }
        $ids = [];
        $everyPage = array_map('intval', (array) $api->option('global_shows_posts', [])) !== [];
        foreach ($everyPage ? $api->pages() : $api->pagesWithMeta('shows_posts', true) as $page) {
            $id = (int) ($page['id'] ?? 0);
            if ($id > 0 && !in_array($id, $skip, true) && ($page['status'] ?? '') === 'published' && ($page['archived_at'] ?? null) === null) {
                $ids[] = $id;
            }
        }
        if ($ids === []) {
            return 0;
        }
        $this->rebuilding = true;
        try {
            $result = $api->rebuildPages(['ids' => $ids]);
            return count((array) ($result['pages'] ?? []));
        } catch (Throwable $e) {
            $this->warnings[] = 'Pages that list posts were not republished: ' . $e->getMessage();
            return 0;
        } finally {
            $this->rebuilding = false;
        }
    }

    private bool $rebuilding = false;

    /**
     * Data for a Latest posts, Tag list, or Archive block.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function dynamicBlockData(PluginApi $api, string $kind, array $data, array $page = []): array
    {
        $options = $this->design($api);
        if ($this->blockItems === null) {
            $this->blockItems = [];
            foreach ($this->listedPosts($api) as $post) {
                $this->blockItems[] = $this->itemFor($api, $post, $options);
            }
        }
        $ctx = str_starts_with($kind, 'tissue_') ? $this->blockContext($api, $kind, $page, $options) : [];
        return CmsBlocks::data($kind, $data, $this->blockItems, $this->termHref($api, $options), $api->publicPath(CmsPublish::INDEX_PATH), $ctx);
    }

    /** Page number the paginated copy being compiled shows; 1 for the page itself. */
    private int $pageNum = 1;

    /** True once a table of contents block has been seen while compiling, so headings get anchors. */
    private bool $tocWanted = false;

    /**
     * What the page around a tissue block tells it: the current post (fields, older and newer
     * post, headings), the term page it is on, and the page's paginated list.
     *
     * @param array<string, mixed> $page the page being compiled (block.data context)
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function blockContext(PluginApi $api, string $kind, array $page, array $options): array
    {
        $slug = trim((string) ($page['slug'] ?? ''), '/');
        $id = (int) ($page['id'] ?? 0);
        $ctx = ['page' => $this->pageNum];
        if (in_array($kind, [CmsBlocks::POSTS_LIST, CmsBlocks::PAGINATION], true) && $id > 0) {
            if ($kind === CmsBlocks::PAGINATION) {
                try {
                    $ctx['list'] = CmsBlocks::paginatedList(is_array($api->page($id)['blocks'] ?? null) ? $api->page($id)['blocks'] : []);
                } catch (Throwable) {
                    $ctx['list'] = null;
                }
            }
            $ctx['page_href'] = fn (int $n): string => $this->pagedHref($api, $slug, $n);
        }
        if ($kind === CmsBlocks::TITLE && preg_match('#^posts/(tag|category|author)/([^/]+)$#', $slug, $m)) {
            foreach (CmsPublish::terms($this->listedPosts($api), $m[1]) as $name) {
                if (CmsPublish::termSlug($name) === $m[2]) {
                    $ctx['term'] = ['kind' => $m[1], 'name' => $name];
                    break;
                }
            }
        }
        if (in_array($kind, [CmsBlocks::POST_FIELD, CmsBlocks::POST_NAV, CmsBlocks::TOC], true) && $id > 0) {
            $post = (new CmsStore($api))->pages()->find($id);
            if ($post !== null) {
                $listed = $this->listedPosts($api);
                $item = $this->itemFor($api, $post, $options);
                $words = CmsPublish::plainText($post);
                $item['words'] = $words === '' ? 0 : count(preg_split('/\s+/u', $words) ?: []);
                $item['modified'] = CmsDesign::formatDate((string) ($post['updated_at'] ?? ''), (string) $options['date_format'], (bool) $options['date_show_time']);
                $item['modified_datetime'] = CmsPublish::isoDate((string) ($post['updated_at'] ?? ''));
                $item['author_bio'] = $this->authorBio($api, $post);
                $media = $this->mediaFor($api, (string) ($post['featured_image'] ?? ''));
                $item['image_alt'] = trim((string) ($media['alt'] ?? ''));
                $ctx['post'] = $item;
                $near = CmsPublish::neighbours($listed, $post);
                $ctx['older'] = $near['older'] === null ? null : $this->itemFor($api, $near['older'], $options);
                $ctx['newer'] = $near['newer'] === null ? null : $this->itemFor($api, $near['newer'], $options);
                if ($kind === CmsBlocks::TOC) {
                    $this->tocWanted = true;
                    $ctx['toc'] = CmsContent::render((string) ($post['body_html'] ?? ''), ['anchors' => true, 'toc' => 'off', 'blocks' => false])['toc'];
                }
            }
        }
        return $ctx;
    }

    /** Bio for a post's author: the post's own, else the matching Sneeze user's, else empty. */
    private function authorBio(PluginApi $api, array $post): string
    {
        $bio = trim((string) ($post['author_bio'] ?? ''));
        $name = trim((string) ($post['author_name'] ?? ''));
        if ($bio !== '' || $name === '') {
            return $bio;
        }
        try {
            foreach ($api->users() as $user) {
                $names = [(string) ($user['username'] ?? ''), (string) ($user['display_name'] ?? ''), (string) ($user['name'] ?? '')];
                if (in_array($name, $names, true)) {
                    return trim((string) ($user['bio'] ?? $user['about'] ?? ''));
                }
            }
        } catch (Throwable) {
            // No user list: no bio.
        }
        return '';
    }

    /** Address of page $n of a paginated listing page: the page itself, then slug/page/N/. */
    private function pagedHref(PluginApi $api, string $slug, int $n): string
    {
        $base = $slug === '' || $slug === 'index' ? '' : $slug;
        if ($n <= 1) {
            return $api->publicPath($base === '' ? 'index.html' : $base . '.html');
        }
        return $api->publicPath(($base === '' ? '' : $base . '/') . 'page/' . $n . '/');
    }

    /**
     * Publish /slug/page/2/, /3/ and so on for each page whose Posts list splits into pages, and
     * remove the ones that are no longer needed. Plain static files; nothing reads /sneeze/.
     *
     * @return int files written
     */
    private function publishPaginated(PluginApi $api): int
    {
        $written = [];
        $this->resetCaches();
        try {
            $pages = $api->pagesWithMeta('shows_posts', true);
        } catch (Throwable) {
            $pages = [];
        }
        foreach ($pages as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id < 1 || ($row['status'] ?? '') !== 'published' || ($row['archived_at'] ?? null) !== null) {
                continue;
            }
            try {
                $page = $api->page($id);
                $blocks = is_array($page['blocks'] ?? null) ? $page['blocks'] : [];
                $list = CmsBlocks::paginatedList($blocks);
                if ($list === null) {
                    continue;
                }
                $this->dynamicBlockData($api, CmsBlocks::POSTS_LIST, $list, $page);
                $total = CmsBlocks::pageCount($list, $this->blockItems ?? []);
                $slug = trim((string) ($page['slug'] ?? ''), '/');
                $base = $slug === '' || $slug === 'index' ? '' : $slug . '/';
                for ($n = 2; $n <= $total; $n++) {
                    $this->pageNum = $n;
                    $path = $base . 'page/' . $n . '/index.html';
                    $content = $api->renderBlocks($blocks, ['id' => $id, 'slug' => $slug, 'title' => (string) ($page['title'] ?? ''), 'lang' => (string) ($page['lang'] ?? '')]);
                    $api->writeSiteFile($path, $api->compileDocument([
                        'template_id' => (int) ($page['template_id'] ?? 0),
                        'page' => array_merge($page, ['title' => trim((string) ($page['title'] ?? '') . ' – page ' . $n, ' –')]),
                        'content' => $content,
                    ]));
                    $api->declareOutput($path);
                    $written[] = $path;
                }
            } catch (Throwable $e) {
                $this->warnings[] = 'Pages for “' . (string) ($row['title'] ?? $id) . '” were not published: ' . $e->getMessage();
            } finally {
                $this->pageNum = 1;
            }
        }
        $before = array_map('strval', (array) $api->option('paged_files', []));
        foreach (array_diff($before, $written) as $stale) {
            $api->removeSiteFile($stale);
        }
        sort($written);
        if ($written !== $before) {
            $api->setOption('paged_files', $written);
        }
        return count($written);
    }

    /** @var list<array<string, mixed>>|null listed posts as block rows, this request */
    private ?array $blockItems = null;

    /**
     * head.tags: a link to the posts feed on every page once there is one, and article tags
     * (date, author, section, tags, and the post image when no social image is set) on pages
     * listed on posts.html.
     *
     * @param list<mixed> $tags
     * @param array<string, mixed> $meta
     * @return list<mixed>
     */
    private function headTags(PluginApi $api, array $tags, array $meta): array
    {
        $esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        if (in_array('feed.xml', $this->writtenPaths($api), true)) {
            $site = $api->site();
            $tags[] = '<link rel="alternate" type="application/rss+xml" title="' . $esc(trim((string) ($site['title'] ?? '') . ' posts')) . '" href="' . $esc($api->publicPath('feed.xml')) . '">';
        }
        $tags = $this->outsideHeadTags($api, $tags);
        // The page may be a draft until this publish finishes, so look at its fields, not the list.
        $id = (int) ($meta['id'] ?? 0);
        $post = null;
        foreach ($id > 0 ? $api->pagesWithMeta('list_as_post', true) : [] as $page) {
            if ((int) ($page['id'] ?? 0) === $id) {
                $post = $this->pageAsPost($page);
                break;
            }
        }
        if ($post === null) {
            return $tags;
        }
        $tags = array_values(array_filter($tags, static fn (mixed $t): bool => !is_string($t) || !preg_match('/property="og:type"/', $t)));
        $tags[] = '<meta property="og:type" content="article">';
        $iso = CmsPublish::isoDate((string) $post['published_at']);
        if ($iso !== '') {
            $tags[] = '<meta property="article:published_time" content="' . $esc($iso) . '">';
        }
        if ((string) $post['author_name'] !== '') {
            $tags[] = '<meta property="article:author" content="' . $esc((string) $post['author_name']) . '">';
        }
        foreach ($post['categories'] as $name) {
            $tags[] = '<meta property="article:section" content="' . $esc((string) $name) . '">';
        }
        foreach ($post['tags'] as $name) {
            $tags[] = '<meta property="article:tag" content="' . $esc((string) $name) . '">';
        }
        $image = trim((string) ($post['meta_image'] ?? ''));
        if (trim((string) ($meta['og_image'] ?? '')) === '' && $image !== '') {
            $url = preg_match('#^https?://#i', $image) ? $image : $api->publicPath($image);
            $tags[] = '<meta property="og:image" content="' . $esc($url) . '">';
            $tags[] = '<meta name="twitter:image" content="' . $esc($url) . '">';
        }
        return $tags;
    }

    /** Forget what this request has read about posts, pages and media. */
    private function resetCaches(): void
    {
        $this->scanned = null;
        $this->pagePosts = null;
        $this->blockItems = null;
        $this->generatedDocs = null;
        $this->mediaIndex = null;
        CmsStore::forgetPages();
    }

    /** @var list<array<string, mixed>>|null Sneeze pages listed on posts.html, this request. */
    private ?array $pagePosts = null;

    /**
     * Published Sneeze pages with "List on posts.html" ticked, shaped like posts.
     *
     * @return list<array<string, mixed>>
     */
    private function listedPages(PluginApi $api): array
    {
        if ($this->pagePosts !== null) {
            return $this->pagePosts;
        }
        $this->pagePosts = [];
        foreach ($api->pagesWithMeta('list_as_post', true) as $page) {
            $slug = trim((string) ($page['slug'] ?? ''), '/');
            if (($page['status'] ?? '') !== 'published' || ($page['archived_at'] ?? null) !== null || $slug === '' || $slug === 'posts') {
                continue;
            }
            $this->pagePosts[] = $this->pageAsPost($page);
        }
        return $this->pagePosts;
    }

    /**
     * A Sneeze page with its CMS page fields, shaped like a post.
     *
     * @param array<string, mixed> $page a pagesWithMeta() row
     * @return array<string, mixed>
     */
    private function pageAsPost(array $page): array
    {
        $slug = trim((string) ($page['slug'] ?? ''), '/');
        $split = static fn (mixed $v): array => CmsStore::stringList(is_string($v) ? $v : '');
        $meta = is_array($page['meta'] ?? null) ? $page['meta'] : [];
        $date = trim((string) ($meta['post_date'] ?? ''));
        $date = $date !== '' ? $date . ' 00:00:00' : (string) ($page['published_at'] ?? $page['updated_at'] ?? '');
        $stamp = CmsPublish::timestamp($date);
        $metaImage = trim((string) ($meta['image'] ?? ''));
        $description = trim((string) ($page['seo_description'] ?? ''));
        return [
            'id' => 0,
            'page_id' => (int) $page['id'],
            'source' => 'page',
            'title' => (string) ($page['title'] ?? $slug),
            'slug' => $slug,
            'file' => '',
            'path' => ($slug === 'index' ? 'index' : $slug) . '.html',
            'excerpt' => $description,
            'seo_description' => $description,
            'featured_image' => $metaImage !== '' ? $metaImage : trim((string) ($page['og_image'] ?? '')),
            'meta_image' => $metaImage,
            'author_name' => trim((string) ($meta['author'] ?? '')),
            'categories' => $split($meta['category'] ?? ''),
            'tags' => $split($meta['tags'] ?? ''),
            'body_text' => $description,
            'status' => 'published',
            'published_at' => $stamp === null ? '' : date('Y-m-d H:i:s', $stamp),
            'updated_at' => (string) ($page['updated_at'] ?? ''),
        ];
    }

    /** @return list<int> */
    private function listedPageIds(PluginApi $api): array
    {
        return array_map(static fn (array $p): int => (int) $p['page_id'], $this->listedPages($api));
    }

    /**
     * One list row (posts/index.json, {{#each posts}}, blocks).
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function itemFor(PluginApi $api, array $post, array $options): array
    {
        return CmsPublish::indexItem($post, $api->publicPath(CmsPublish::postPath($post)), $options);
    }

    /** @return callable(string, string): string */
    private function termHref(PluginApi $api, array $options): callable
    {
        return function (string $kind, string $name) use ($api, $options): string {
            if ($kind === 'author' && empty($options['author_pages'])) {
                return '';
            }
            if ($options['taxonomy_pages']) {
                return $api->publicPath(CmsPublish::termPath($kind, $name));
            }
            return $api->publicPath(CmsPublish::INDEX_PATH) . '?' . $kind . '=' . rawurlencode($name);
        };
    }

    /** @var array<string, array<string, mixed>>|null library images by path, this request */
    private ?array $mediaIndex = null;

    /**
     * The media library item for an image path, for its focal point, crops, alt text and size.
     *
     * @return array<string, mixed>|null
     */
    private function mediaFor(PluginApi $api, string $path): ?array
    {
        $path = ltrim(trim($path), '/');
        if ($path === '' || preg_match('#^(data:|[a-z][a-z0-9+.-]*://)#i', $path)) {
            return null;
        }
        if ($this->mediaIndex === null) {
            $this->mediaIndex = [];
            try {
                for ($offset = 0; $offset < 20000; $offset += 500) {
                    $page = $api->media(['type' => 'image', 'limit' => 500, 'offset' => $offset]);
                    foreach ($page as $item) {
                        if (is_array($item) && ($item['path'] ?? '') !== '') {
                            $this->mediaIndex[ltrim((string) $item['path'], '/')] = $item;
                        }
                    }
                    if (count($page) < 500) {
                        break;
                    }
                }
            } catch (Throwable) {
                // No media library to ask; images keep the default centre.
            }
        }
        return $this->mediaIndex[$path] ?? null;
    }

    /**
     * Changes whenever the studio code changes. cms.js imports the real code
     * with it in the URL, because the studio caches plugin assets for an hour
     * and a stale script would not match the fresh workspace HTML.
     */
    private function build(): string
    {
        $manifest = json_decode((string) @file_get_contents(__DIR__ . '/plugin.json'), true);
        $version = is_array($manifest) ? (string) ($manifest['version'] ?? '') : '';
        $stamp = @filemtime(__DIR__ . '/assets/cms-app.js');
        return $version . '-' . ($stamp === false ? '0' : (string) $stamp);
    }

    /** Runs after an admin enables the plugin: make sure the templates and block types exist. */
    public function onEnable(PluginApi $api): void
    {
        (new CmsStore($api))->ensureBuiltin();
        $this->ensureTemplate($api);
        $this->registerBlockTypes($api);
    }

    /**
     * Published posts are plain files that keep working without the plugin, so disabling
     * it leaves them in place.
     */
    public function onDisable(PluginApi $api): void
    {
        unset($api);
    }

    /**
     * Remove the files the CMS wrote: post pages, redirects it left for old posts, posts.html,
     * the json, feeds, and tag and category pages. Files someone put in posts/ by hand stay.
     * Sneeze keeps a backup of each removed file. Core removes the plugin options afterwards.
     */
    public function onUninstall(PluginApi $api): void
    {
        $paths = $this->ownedPaths($api);
        foreach ($paths as $path) {
            $api->removeSiteFile($path);
        }
        $api->audit('uninstall', 'Removed ' . count($paths) . ' published CMS files');
    }

    /**
     * Every site file the CMS wrote and still owns. posts.html is left out when a host page
     * with slug "posts" publishes it.
     *
     * @return list<string>
     */
    private function ownedPaths(PluginApi $api): array
    {
        // outputs() lists the files declared with declareOutput() and the generated pages Sneeze wrote.
        $paths = [...$this->writtenPaths($api), ...$api->outputs()];
        foreach ($this->cmsFileNames($api) as $name) {
            $paths[] = 'posts/' . $name . '.html';
        }
        // Files every earlier version wrote, before the CMS kept a list.
        array_push($paths, CmsPublish::JSON_PATH, 'feed.xml', CmsPublish::INDEX_PATH, 'posts/index.html');
        $out = [];
        foreach (array_unique($paths) as $path) {
            if ($path === CmsPublish::INDEX_PATH && $this->hostPageOwns($api, 'posts')) {
                continue;
            }
            if ($path === 'posts/index.html' && $this->hostPageOwns($api, 'posts/index')) {
                continue;
            }
            // A post page's file is Sneeze's; the page stays (as an ordinary page) after uninstall.
            if (str_ends_with($path, '.html') && $this->hostPageOwns($api, substr($path, 0, -5))) {
                continue;
            }
            if ($this->siteFileExists($api, $path)) {
                $out[] = $path;
            }
        }
        sort($out);
        return $out;
    }

    private function siteFileExists(PluginApi $api, string $path): bool
    {
        try {
            return $api->readSiteFile($path) !== null;
        } catch (Throwable) {
            // Too large to read, but there.
            return true;
        }
    }

    /** @return list<string> */
    private function writtenPaths(PluginApi $api): array
    {
        $paths = [];
        foreach ((array) $api->option(self::WRITTEN_PATHS, []) as $path) {
            if (is_string($path) && $path !== '') {
                $paths[] = $path;
            }
        }
        return $paths;
    }

    /**
     * Paths a deploy should send besides core's: every file in posts/, so hand-made posts and
     * their images go out too. The files the CMS writes are declared with declareOutput().
     *
     * @return list<string>
     */
    private function deployPaths(PluginApi $api): array
    {
        $paths = [];
        foreach ($api->listSiteFiles('posts', true) as $item) {
            if (($item['type'] ?? '') === 'file') {
                $paths[] = (string) $item['path'];
            }
        }
        return array_values(array_unique($paths));
    }

    /**
     * Site search entries for every listed post (search.entries).
     *
     * @return list<array<string, string>>
     */
    private function searchEntries(PluginApi $api): array
    {
        $out = [];
        foreach ($this->listedPosts($api) as $post) {
            // CMS posts and listed pages are Sneeze pages, which core already indexes.
            if (($post['source'] ?? 'cms') !== 'file') {
                continue;
            }
            $out[] = [
                't' => (string) ($post['title'] ?? ''),
                'u' => $api->publicPath(CmsPublish::postPath($post)),
                'd' => (string) (trim((string) ($post['seo_description'] ?? '')) ?: ($post['excerpt'] ?? '')),
                'x' => CmsPublish::plainText($post),
            ];
        }
        return $out;
    }

    /**
     * llms.txt links for hand-made files in posts/, under "Posts" (llms.entries). posts.html is generated.
     *
     * @return list<array<string, string>>
     */
    private function llmsEntries(PluginApi $api): array
    {
        $listed = $this->listedPosts($api);
        if ($listed === []) {
            return [];
        }
        $out = [];
        foreach ($listed as $post) {
            if (($post['source'] ?? 'cms') !== 'file') {
                continue;
            }
            $entry = [
                'title' => (string) ($post['title'] ?? ''),
                'url' => $api->publicPath(CmsPublish::postPath($post)),
                'section' => 'Posts',
            ];
            $description = trim((string) ($post['seo_description'] ?? '')) ?: trim((string) ($post['excerpt'] ?? ''));
            if ($description !== '') {
                $entry['description'] = $description;
            }
            $out[] = $entry;
        }
        return $out;
    }

    /** True when a published post shows the media file at $path. */
    private function postsUseMedia(PluginApi $api, string $path): bool
    {
        $path = ltrim($path, '/');
        if ($path === '') {
            return false;
        }
        foreach ($this->publishedPosts((new CmsStore($api))->posts()) as $post) {
            $haystack = (string) ($post['featured_image'] ?? '') . ' ' . (string) ($post['og_image'] ?? '') . ' ' . (string) ($post['body_html'] ?? '');
            if (str_contains($haystack, $path)) {
                return true;
            }
        }
        return false;
    }

    private function registerRoutes(PluginApi $api): void
    {
        $api->route('GET', 'posts', function (array $body, array $query) use ($api): array {
            unset($body);
            $store = new CmsStore($api);
            $id = (int) ($query['id'] ?? 0);
            if ($id > 0) {
                $post = $this->findById($store->posts(), $id);
                return $post ? ['post' => $this->forEditor($api, $post)] : $this->fail('Post not found');
            }
            $this->purgeExpiredTrash($api, $store);
            return [
                'posts' => array_map(function (array $post) use ($api): array {
                    $post = $this->withSchedule($post);
                    $post['address'] = !empty($post['file']) ? $api->publicPath(CmsPublish::postPath($post)) : '';
                    return $post;
                }, $this->sortedPosts($store->posts())),
                'trash_count' => count($store->trash()),
            ];
        });

        $api->route('POST', 'posts', function (array $body) use ($api): array {
            return $this->savePost($api, new CmsStore($api), $body);
        });

        $api->route('DELETE', 'posts', function (array $body, array $query) use ($api): array {
            unset($body);
            return $this->deletePost($api, new CmsStore($api), (int) ($query['id'] ?? 0));
        });

        $this->registerOrphans($api);

        $api->route('GET', 'posts/trash', function () use ($api): array {
            $store = new CmsStore($api);
            $this->purgeExpiredTrash($api, $store);
            return ['posts' => $this->trashList($store), 'days' => CmsStore::TRASH_DAYS];
        });

        $api->route('POST', 'posts/restore', function (array $body) use ($api): array {
            return $this->restorePost($api, new CmsStore($api), (int) ($body['id'] ?? 0));
        });

        // Delete from the trash for good: one post (?id=) or all of it (?all=1).
        $api->route('DELETE', 'posts/trash', function (array $body, array $query) use ($api): array {
            unset($body);
            $store = new CmsStore($api);
            if (!empty($query['all'])) {
                return ['ok' => true, 'deleted' => $this->purgeTrash($api, $store, null, 'Emptied the trash: ')];
            }
            $id = (int) ($query['id'] ?? 0);
            $deleted = $this->purgeTrash($api, $store, [$id]);
            return $deleted > 0 ? ['ok' => true, 'deleted' => $deleted] : $this->fail('That post is not in the trash');
        });

        $api->route('POST', 'posts/bulk', function (array $body) use ($api): array {
            return $this->bulk($api, new CmsStore($api), $body);
        });

        // Writing helpers: counts, readability, SEO checklist, alt text and (on request) a check
        // that the external links in the text still answer.
        $api->route('POST', 'posts/check', function (array $body) use ($api): array {
            $html = $api->cleanHtml($this->libraryPaths($api, (string) ($body['body_html'] ?? '')));
            $report = CmsContent::analyze($html, [
                'title' => (string) ($body['title'] ?? ''),
                'excerpt' => (string) ($body['excerpt'] ?? ''),
                'seo_title' => (string) ($body['seo_title'] ?? ''),
                'seo_description' => (string) ($body['seo_description'] ?? ''),
                'featured_image' => (string) ($body['featured_image'] ?? ''),
                'tags' => $body['tags'] ?? [],
                'categories' => $body['categories'] ?? [],
            ]);
            if (!empty($body['check_links'])) {
                $report['link_results'] = [];
                foreach (array_slice($report['links'], 0, 15) as $link) {
                    if (preg_match('#^https?://#i', $link) === 1) {
                        $report['link_results'][] = CmsContent::checkLink($link);
                    }
                }
            }
            unset($report['images']);
            return $report;
        });

        $api->route('POST', 'posts/duplicate', function (array $body) use ($api): array {
            $store = new CmsStore($api);
            $source = $this->findById($store->posts(), (int) ($body['id'] ?? 0));
            if ($source === null) {
                return $this->fail('Post not found');
            }
            $title = 'Copy of ' . (string) $source['title'];
            $copy = [
                'id' => 0,
                'title' => $title,
                'slug' => CmsStore::slugify('', $title),
                'file' => null,
                'status' => 'draft',
                'published_at' => null,
                'pinned' => false,
                'legacy_id' => 0,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
                'updated_by' => (string) ($api->user()['username'] ?? ''),
            ] + $source;
            $saved = $store->pages()->save($copy, null);
            $this->resetCaches();
            $api->audit('post_created', $title, [
                'label' => 'Duplicated post “' . (string) $source['title'] . '”',
                'post_id' => (int) $saved['id'],
                'from' => (int) $source['id'],
            ]);
            return ['post' => $this->forEditor($api, $saved)];
        });

        // The calendar: move a draft or scheduled post to another day, keeping its time.
        $api->route('POST', 'posts/reschedule', function (array $body) use ($api): array {
            $store = new CmsStore($api);
            $post = $this->findById($store->posts(), (int) ($body['id'] ?? 0));
            if ($post === null) {
                return $this->fail('Post not found');
            }
            if ($post['status'] === 'published' && !CmsPublish::isScheduled($post)) {
                return $this->fail('A live post keeps its date');
            }
            $day = (string) ($body['date'] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1 || strtotime($day) === false) {
                return $this->fail('Pick a date');
            }
            $time = trim((string) ($post['published_at'] ?? '')) !== '' ? date('H:i:s', (int) CmsPublish::timestamp($post['published_at'])) : '09:00:00';
            $record = ['published_at' => $day . ' ' . $time, 'updated_at' => date('Y-m-d H:i:s')] + $post;
            $saved = $store->pages()->save($record, $post);
            $this->resetCaches();
            $api->audit('post_updated', (string) $post['title'], [
                'label' => 'Moved post “' . $post['title'] . '” to ' . $day,
                'post_id' => (int) $post['id'],
                'changes' => CmsPublish::auditChanges($post, $saved),
            ]);
            return ['post' => $this->forEditor($api, $saved)];
        });

        // A draft can be shared by an address nobody can guess. The page is published at that
        // address (noindex, kept out of lists and the sitemap) until the link is turned off.
        $api->route('POST', 'posts/share', function (array $body) use ($api): array {
            $store = new CmsStore($api);
            $post = $this->findById($store->posts(), (int) ($body['id'] ?? 0));
            if ($post === null) {
                return $this->fail('Post not found');
            }
            if ($post['status'] === 'published' && !CmsPublish::isScheduled($post)) {
                return $this->fail('A live post is already public');
            }
            $id = (int) $post['id'];
            $on = !empty($body['on']) && $body['on'] !== 'false';
            $this->syncing = true;
            try {
                if ($on) {
                    $token = $post['share_token'] !== '' ? $post['share_token'] : bin2hex(random_bytes(10));
                    $slug = $store->pages()->freeSlug(CmsPublish::POSTS_PREFIX . 'preview-' . $token, $id);
                    $api->updatePage($id, ['slug' => $slug, 'noindex' => true, 'meta' => ['share_token' => $token, 'robots' => $post['robots'] === 'index,follow' ? null : $post['robots']]]);
                    $this->resetCaches();
                    $api->publish($id);
                } else {
                    if ($post['page_status'] === 'published') {
                        $store->pages()->unpublish($id);
                    }
                    $draft = CmsPublish::POSTS_PREFIX . 'draft-' . CmsStore::slugify((string) $post['slug'], (string) $post['title']);
                    $api->updatePage($id, ['slug' => $store->pages()->freeSlug($draft, $id), 'noindex' => str_contains((string) $post['robots'], 'noindex'), 'meta' => ['share_token' => null]]);
                }
            } catch (Throwable $e) {
                return $this->fail($e->getMessage());
            } finally {
                $this->syncing = false;
            }
            $this->resetCaches();
            $saved = $store->pages()->find($id);
            $api->audit('post_updated', (string) $post['title'], [
                'label' => ($on ? 'Shared a draft link for post “' : 'Turned off the draft link for post “') . $post['title'] . '”',
                'post_id' => $id,
            ]);
            return ['post' => $this->forEditor($api, $saved ?? $post), 'share_url' => $on && $saved ? $api->publicPath((string) $saved['page_slug'] . '.html') : ''];
        });

        // Export every post as JSON, or as Markdown files with front matter in a zip.
        $api->route('GET', 'posts/export', function (array $body, array $query) use ($api): mixed {
            unset($body);
            $posts = (new CmsStore($api))->posts();
            usort($posts, static fn(array $a, array $b): int => strcmp((string) $a['published_at'], (string) $b['published_at']));
            $format = ($query['format'] ?? 'json') === 'markdown' ? 'markdown' : 'json';
            $stamp = date('Y-m-d');
            if ($format === 'json') {
                $rows = [];
                foreach ($posts as $post) {
                    $rows[] = $this->exportRow($api, $post);
                }
                return $api->download((string) json_encode(['posts' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'posts-' . $stamp . '.json', 'application/json');
            }
            $files = [];
            foreach ($posts as $post) {
                $row = $this->exportRow($api, $post);
                $front = ['title' => $row['title'], 'slug' => $row['slug'], 'date' => $row['published_at'], 'draft' => $row['status'] === 'draft' ? 'true' : '', 'excerpt' => $row['excerpt'],
                    'author' => $row['author_name'], 'image' => $row['featured_image'], 'tags' => $row['tags'], 'categories' => $row['categories']];
                $lines = ['---'];
                foreach ($front as $key => $value) {
                    if (is_array($value)) {
                        if ($value !== []) {
                            $lines[] = $key . ': [' . implode(', ', array_map(fn(string $v): string => json_encode($v, JSON_UNESCAPED_UNICODE), $value)) . ']';
                        }
                    } elseif ($value !== '' && $value !== null) {
                        $lines[] = $key . ': ' . json_encode((string) $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    }
                }
                $lines[] = '---';
                $name = substr((string) ($row['published_at'] ?: $stamp), 0, 10) . '-' . ($row['slug'] ?: 'post-' . $post['id']) . '.md';
                $files[$name] = implode("\n", $lines) . "\n\n" . CmsContent::toMarkdown((string) $post['body_html']);
            }
            if (!class_exists(ZipArchive::class)) {
                return $this->fail('The zip extension is not available; export as JSON instead');
            }
            $tmp = $api->tempFile();
            $zip = new ZipArchive();
            if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
                @unlink($tmp);
                return $this->fail('Could not build the export');
            }
            foreach ($files as $name => $text) {
                $zip->addFromString($name, $text);
            }
            $zip->close();
            return $api->downloadFile($tmp, 'posts-' . $stamp . '.zip', 'application/zip');
        });

        // Import from WordPress (WXR), Markdown files or this plugin's JSON. Posts keep their
        // dates; published ones go live and their old addresses redirect to the new ones.
        $api->route('POST', 'posts/import', function (array $body) use ($api): array {
            return $this->importPosts($api, new CmsStore($api), $body);
        });

        // Snippets are pieces of text to insert; templates are starting points for new posts.
        $api->route('GET', 'posts/snippets', function () use ($api): array {
            return ['snippets' => $this->snippets($api)];
        });
        $api->route('POST', 'posts/snippets', function (array $body) use ($api): array {
            $name = mb_substr(trim((string) ($body['name'] ?? '')), 0, 80);
            if ($name === '') {
                return $this->fail('Name required');
            }
            $kind = ($body['kind'] ?? '') === 'template' ? 'template' : 'snippet';
            $html = $api->cleanHtml($this->libraryPaths($api, (string) ($body['html'] ?? '')));
            $list = $this->snippets($api);
            $id = (int) ($body['id'] ?? 0);
            $found = false;
            foreach ($list as &$row) {
                if ($id > 0 && (int) $row['id'] === $id) {
                    $row = ['id' => $id, 'name' => $name, 'kind' => $kind, 'html' => $html];
                    $found = true;
                }
            }
            unset($row);
            if (!$found) {
                $next = (int) $api->option('next_snippet_id', 0);
                $id = max($next, ...array_map(static fn(array $r): int => (int) $r['id'] + 1, $list ?: [['id' => 0]]));
                $api->setOption('next_snippet_id', $id + 1);
                $list[] = ['id' => $id, 'name' => $name, 'kind' => $kind, 'html' => $html];
            }
            $api->setOption('snippets', array_values($list));
            return ['snippets' => $list];
        });
        $api->route('DELETE', 'posts/snippets', function (array $body, array $query) use ($api): array {
            unset($body);
            $id = (int) ($query['id'] ?? 0);
            $list = array_values(array_filter($this->snippets($api), static fn(array $r): bool => (int) $r['id'] !== $id));
            $api->setOption('snippets', $list);
            return ['snippets' => $list];
        });

        // The Post side tab in the canvas (Pro mode): the post fields that are not page settings.
        $api->route('POST', 'posts/details', function (array $body) use ($api): array {
            $id = (int) ($body['id'] ?? 0);
            $post = (new CmsStore($api))->pages()->find($id);
            if ($post === null) {
                return $this->fail('Post not found');
            }
            $values = [
                'excerpt' => trim((string) ($body['excerpt'] ?? '')),
                'series' => mb_substr(trim((string) ($body['series'] ?? '')), 0, 120),
                'author_url' => trim((string) ($body['author_url'] ?? '')),
                'pinned' => !empty($body['pinned']) && $body['pinned'] !== 'false',
                'type' => in_array((string) ($body['post_type'] ?? ''), ['link', 'note'], true) ? (string) $body['post_type'] : '',
                'link' => $this->cleanLink((string) ($body['link_url'] ?? '')),
            ];
            foreach ($values as $key => $value) {
                $api->setPageMeta($id, $key, $value === '' || $value === false ? null : $value);
            }
            $api->setPageMeta($id, 'updated_at', date('Y-m-d H:i:s'));
            $this->resetCaches();
            $api->audit('post_updated', (string) $post['title'], [
                'label' => 'Edited the details of post “' . $post['title'] . '”',
                'post_id' => $id,
                'changes' => CmsPublish::auditChanges($post, array_merge($post, $values)),
            ]);
            return ['post' => $this->forEditor($api, (new CmsStore($api))->pages()->find($id) ?? $post)];
        });

        // Versions are Sneeze's page history now (the studio's History panel); this only says so.
        $api->route('GET', 'posts/revisions', function (array $body, array $query) use ($api): array {
            unset($body);
            $id = (int) ($query['id'] ?? 0);
            if ((new CmsStore($api))->pages()->find($id) === null) {
                return $this->fail('Post not found');
            }
            return ['revisions' => [], 'history' => true, 'page_id' => $id];
        });

        $api->route('POST', 'posts/preview', function (array $body) use ($api): array {
            $record = $this->buildRecord($api, new CmsStore($api), (new CmsStore($api))->posts(), $body, true);
            if (isset($record['error'])) {
                return $this->fail((string) $record['error']);
            }
            return ['html' => $this->postPreview($api, $record)];
        });

        $api->route('POST', 'posts/publish', function () use ($api): array {
            $this->warnings = [];
            $posts = $this->syncPublication($api);
            $api->audit('publish', count($posts) . ' posts', [
                'label' => 'Published ' . count($posts) . ' ' . (count($posts) === 1 ? 'post' : 'posts')
                    . ($this->republished > 0 ? ' and republished ' . $this->republished . ' ' . ($this->republished === 1 ? 'page' : 'pages') . ' that list them' : ''),
                'posts' => count($posts),
                'pages_republished' => $this->republished,
                'files' => array_slice(array_map(static fn (array $p): string => CmsPublish::postPath($p), $posts), 0, 50),
            ]);
            $written = [];
            foreach ($posts as $post) {
                $written[] = [
                    'id' => $post['id'],
                    'slug' => $post['slug'],
                    'path' => CmsPublish::postPath($post),
                    'address' => $api->publicPath(CmsPublish::postPath($post)),
                    'title' => (string) ($post['title'] ?? ''),
                ];
            }
            return [
                'ok' => true,
                'posts' => $written,
                'index' => CmsPublish::INDEX_PATH,
                'json' => CmsPublish::JSON_PATH,
                'pages_republished' => $this->republished,
                'warnings' => $this->warnings,
            ];
        });

        $api->route('POST', 'markdown', function (array $body) use ($api): array {
            $html = $api->cleanHtml(CmsMarkdown::toHtml((string) ($body['markdown'] ?? '')));
            return ['html' => $this->studioImages($api, $html)];
        });

        $api->route('GET', 'sources', function (array $body, array $query) use ($api): array {
            unset($body);
            $store = new CmsStore($api);
            $id = (int) ($query['id'] ?? 0);
            if ($id > 0) {
                $source = $this->findById($store->sources(), $id);
                if ($source === null) {
                    return $this->fail('Source not found');
                }
                return [
                    'source' => $source,
                    'entries' => CmsSync::entriesFor($store->entries(), $id),
                ];
            }
            return ['sources' => $store->sources()];
        });

        $api->route('POST', 'sources', function (array $body) use ($api): array {
            return $this->saveSource(new CmsStore($api), $body);
        }, ['admin' => true]);

        $api->route('DELETE', 'sources', function (array $body, array $query) use ($api): array {
            unset($body);
            return $this->deleteSource(new CmsStore($api), (int) ($query['id'] ?? 0));
        }, ['admin' => true]);

        $api->route('POST', 'sources/sync', function (array $body, array $query) use ($api): array {
            $id = (int) ($body['id'] ?? $query['id'] ?? 0);
            return $this->syncSource($api, new CmsStore($api), $id);
        }, ['admin' => true]);

        $api->route('GET', 'design', function () use ($api): array {
            return $this->designState($api);
        }, ['admin' => true]);

        $api->route('POST', 'design/preview', function (array $body) use ($api): array {
            return ['html' => $this->designPreview($api, $body)];
        }, ['admin' => true]);

        $api->route('POST', 'design/options', function (array $body) use ($api): array {
            $api->setOption('design', CmsDesign::clean($body['options'] ?? []));
            $api->audit('design_options_saved');
            return $this->designState($api);
        }, ['admin' => true]);

        $api->route('POST', 'design/template', function (array $body) use ($api): array {
            $kind = (string) ($body['kind'] ?? '');
            if (!in_array($kind, CmsDesign::KINDS, true)) {
                return $this->fail('Unknown template');
            }
            if (!empty($body['reset'])) {
                $code = CmsDesign::defaultTemplate($kind);
            } else {
                $code = [
                    'html' => (string) ($body['html'] ?? ''),
                    'css' => (string) ($body['css'] ?? ''),
                    'js' => (string) ($body['js'] ?? ''),
                ];
                if (trim($code['html']) === '') {
                    return $this->fail('Template HTML cannot be empty');
                }
            }
            $this->saveKindTemplate($api, $kind, $code, $this->templateBySlug($api, $kind));
            $api->audit(!empty($body['reset']) ? 'template_reset' : 'template_saved', $kind);
            return $this->designState($api);
        }, ['admin' => true]);

        // Make posts.html an ordinary Sneeze page (slug "posts") so it can be edited with blocks in the studio.
        $api->route('POST', 'posts/page', function () use ($api): array {
            try {
                return $this->ensurePostsPage($api);
            } catch (Throwable $e) {
                return $this->fail($e->getMessage());
            }
        }, ['admin' => true]);

        $api->route('GET', 'posts/files', function () use ($api): array {
            $files = [];
            foreach ($this->sortedPosts($this->scanPostFiles($api)) as $post) {
                $files[] = [
                    'file' => CmsPublish::postPath($post),
                    'title' => (string) $post['title'],
                    'published_at' => (string) $post['published_at'],
                ];
            }
            return ['files' => $files];
        });

        $api->route('GET', 'settings', function () use ($api): array {
            return CmsSettings::read($api);
        }, ['admin' => true]);

        $api->route('POST', 'settings', function (array $body) use ($api): array {
            return CmsSettings::save($api, $body);
        }, ['admin' => true]);

        $api->route('GET', 'me', function () use ($api): array {
            $user = $api->user();
            if ($user === null) {
                return $this->fail('Not signed in');
            }
            return [
                'id' => (int) $user['id'],
                'username' => (string) $user['username'],
                'role' => (string) $user['role'],
                'build' => $this->build(),
                'posts_url' => $api->publicPath(CmsPublish::INDEX_PATH),
                'extended' => true,
                'languages' => (array) ($api->languages()['items'] ?? []),
                'podcast' => !empty($this->design($api)['podcast_enabled']),
            ];
        });

        $api->route('GET', 'media', function () use ($api): array {
            return ['media' => $api->media()];
        });
    }

    /** @param array<string, mixed> $body */
    private function savePost(PluginApi $api, CmsStore $store, array $body): array
    {
        $posts = $store->posts();
        $record = $this->buildRecord($api, $store, $posts, $body, false);
        if (isset($record['error'])) {
            return $this->fail((string) $record['error']);
        }
        $previous = (int) $record['id'] > 0 ? $this->findById($posts, (int) $record['id']) : null;
        // The page keeps its history (Sneeze checkpoints the draft before every save).
        $record = $store->pages()->save($record, $previous);
        $this->resetCaches();
        $this->syncPostEntry($store, $record, (string) $record['updated_at']);
        $builtin = $store->ensureBuiltin();
        $this->applyBindings($api, $store, (int) $builtin['id']);
        $api->audit($previous !== null ? 'post_updated' : 'post_created', (string) $record['title'], [
            'label' => ($previous !== null ? 'Edited post “' : 'Created post “') . $record['title'] . '”',
            'post_id' => (int) $record['id'],
            'status' => CmsPublish::isScheduled($record) && $record['status'] === 'published' ? 'scheduled' : (string) $record['status'],
            'changes' => CmsPublish::auditChanges($previous, $record),
        ]);
        return ['post' => $this->forEditor($api, $record)];
    }

    /**
     * A post for the edit form: body_editor is the body with library images pointing at the
     * studio, so the rich text editor can show them.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    /** @return list<array{id: int, name: string, kind: string, html: string}> */
    private function snippets(PluginApi $api): array
    {
        $out = [];
        foreach ((array) $api->option('snippets', []) as $row) {
            if (is_array($row) && (int) ($row['id'] ?? 0) > 0) {
                $out[] = ['id' => (int) $row['id'], 'name' => (string) ($row['name'] ?? ''), 'kind' => ($row['kind'] ?? '') === 'template' ? 'template' : 'snippet', 'html' => (string) ($row['html'] ?? '')];
            }
        }
        return $out;
    }

    /**
     * The same post in other languages, from the page translation group.
     *
     * @param list<array<string, mixed>> $listed
     * @return list<array{lang: string, title: string, href: string}>
     */
    private function translationsOf(PluginApi $api, array $post, array $listed): array
    {
        $group = (int) ($post['translation_group'] ?? 0);
        if ($group < 1) {
            return [];
        }
        $out = [];
        foreach ($listed as $other) {
            if ((int) ($other['id'] ?? 0) !== (int) ($post['id'] ?? 0) && (int) ($other['translation_group'] ?? 0) === $group) {
                $out[] = ['lang' => (string) $other['lang'], 'title' => (string) $other['title'], 'href' => $api->publicPath(CmsPublish::postPath($other))];
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function exportRow(PluginApi $api, array $post): array
    {
        return [
            'title' => (string) $post['title'],
            'slug' => (string) $post['slug'],
            'status' => (string) $post['status'],
            'published_at' => (string) ($post['published_at'] ?? ''),
            'excerpt' => (string) $post['excerpt'],
            'featured_image' => (string) $post['featured_image'],
            'author_name' => (string) $post['author_name'],
            'coauthors' => $post['coauthors'],
            'tags' => $post['tags'],
            'categories' => $post['categories'],
            'series' => (string) $post['series'],
            'lang' => (string) $post['lang'],
            'address' => !empty($post['file']) ? $api->publicPath(CmsPublish::postPath($post)) : '',
            'body_html' => (string) $post['body_html'],
        ];
    }

    /**
     * The import.post filter: store a post found by Sneeze's site importer as a draft Tissue post.
     * Returns the result array that tells Sneeze the post is handled, or the value unchanged when
     * the post is not ours to take (another plugin already took it, or it has no title).
     *
     * @param array<string, mixed> $post the filter payload
     * @return mixed
     */
    public function importPostFromSite(PluginApi $api, mixed $value, array $post): mixed
    {
        if (is_array($value)) {
            return $value;
        }
        $title = trim((string) ($post['title'] ?? ''));
        if ($title === '') {
            return $value;
        }
        $store = new CmsStore($api);
        $slug = CmsStore::slugify((string) ($post['slug'] ?? ''), $title);
        foreach ([...$store->posts(), ...$store->trash()] as $existing) {
            if ((string) $existing['slug'] === $slug) {
                // Same slug: leave the existing post alone and report it.
                return ['id' => (int) $existing['id'], 'slug' => $slug, 'skipped' => true, 'reason' => 'A post with this slug already exists'];
            }
        }
        $html = (string) ($post['html'] ?? '');
        $date = trim((string) ($post['date'] ?? ''));
        $categories = array_values(array_filter(array_map('strval', (array) ($post['categories'] ?? []))));
        $form = [
            'title' => $title,
            'slug' => $slug,
            'status' => 'draft',
            'published_at' => $date !== '' && CmsPublish::timestamp($date) !== null ? $date : null,
            'excerpt' => trim((string) ($post['excerpt'] ?? '')),
            'featured_image' => $this->firstLocalImage($html),
            'author_name' => trim((string) ($post['author'] ?? '')),
            'categories' => $categories,
            'tags' => array_values(array_filter(array_map('strval', (array) ($post['tags'] ?? [])))),
            'body_html' => $html,
        ];
        try {
            $record = $this->buildRecord($api, $store, $store->posts(), $form, false);
            if (isset($record['error'])) {
                return ['id' => null, 'slug' => $slug, 'skipped' => true, 'reason' => (string) $record['error']];
            }
            $saved = $store->pages()->save($record, null);
        } catch (Throwable $e) {
            return $value;
        }
        $this->resetCaches();
        $store->pages()->reset();
        return ['id' => (int) $saved['id'], 'slug' => (string) ($saved['slug'] ?? $slug)];
    }

    /** The first image in the HTML that is a site or library path, not a remote URL. */
    private function firstLocalImage(string $html): string
    {
        if (preg_match_all('#<img\b[^>]*\ssrc\s*=\s*"([^"]+)"#i', $html, $found)) {
            foreach ($found[1] as $src) {
                if (!preg_match('#^(?:[a-z][a-z0-9+.-]*:|//)#i', $src)) {
                    return ltrim($src, '/');
                }
            }
        }
        return '';
    }

    /**
     * @param array<string, mixed> $body format (wxr|markdown|json) and content or documents
     * @return array<string, mixed>
     */
    private function importPosts(PluginApi $api, CmsStore $store, array $body): array
    {
        $format = (string) ($body['format'] ?? '');
        $items = [];
        if ($format === 'wxr') {
            $items = CmsImport::wxr((string) ($body['content'] ?? ''));
        } elseif ($format === 'json') {
            $items = CmsImport::json((string) ($body['content'] ?? ''));
        } elseif ($format === 'markdown') {
            foreach ((array) ($body['documents'] ?? []) as $doc) {
                $name = is_array($doc) ? (string) ($doc['name'] ?? '') : '';
                $text = is_array($doc) ? (string) ($doc['text'] ?? '') : (string) $doc;
                $fallback = ucfirst(trim((string) preg_replace('/[-_]+/', ' ', (string) preg_replace('/^\d{4}-\d{2}-\d{2}-|\.(md|markdown)$/i', '', basename($name)))));
                $item = CmsImport::markdown($text, $fallback);
                if ($item !== null) {
                    $items[] = $item;
                }
            }
        } else {
            return $this->fail('Choose WordPress, Markdown or JSON');
        }
        if ($items === []) {
            return $this->fail('No posts found in that file');
        }
        $items = array_slice($items, 0, 500);

        $posts = $store->posts();
        $taken = [];
        foreach ([...$posts, ...$store->trash()] as $post) {
            $taken[(string) $post['slug']] = true;
        }
        $created = [];
        $skipped = 0;
        foreach ($items as $item) {
            $title = trim((string) $item['title']);
            $slug = CmsStore::slugify((string) $item['slug'], $title);
            $base = $slug;
            for ($n = 2; isset($taken[$slug]); $n++) {
                $slug = $base . '-' . $n;
            }
            $form = [
                'title' => $title,
                'slug' => $slug,
                'status' => $item['status'],
                'published_at' => $item['published_at'] !== '' ? $item['published_at'] : null,
                'excerpt' => $item['excerpt'],
                'featured_image' => $item['featured_image'],
                'author_name' => $item['author_name'],
                'categories' => $item['categories'],
                'tags' => $item['tags'],
                'lang' => $item['lang'],
            ];
            if ($item['body_html'] !== '') {
                $form['body_html'] = $item['body_html'];
            } else {
                $form['body_html'] = CmsMarkdown::toHtml((string) $item['body_markdown']);
            }
            $record = $this->buildRecord($api, $store, [], $form, false);
            if (isset($record['error'])) {
                $skipped++;
                continue;
            }
            // Written dates stay as they were; a post that is already live must not look new.
            if ($item['status'] === 'published' && $item['published_at'] === '') {
                $record['published_at'] = date('Y-m-d H:i:s');
            }
            try {
                $saved = $store->pages()->save($record, null);
            } catch (Throwable $e) {
                $skipped++;
                continue;
            }
            $taken[$slug] = true;
            $created[(int) $saved['id']] = (array) $item['redirect_from'];
        }
        $this->resetCaches();
        $this->syncPublication($api);
        $redirects = 0;
        $warnings = [];
        foreach ($created as $id => $from) {
            $post = $store->pages()->find((int) $id);
            if ($post === null || empty($post['file'])) {
                continue;
            }
            foreach ($from as $old) {
                try {
                    $api->redirect($old, '/' . CmsPublish::postPath($post), 301);
                    $redirects++;
                } catch (Throwable $e) {
                    $warnings[] = 'No redirect from ' . $old . ': ' . $e->getMessage();
                }
            }
        }
        $store->pages()->reset();
        $api->audit('posts_imported', count($created) . ' posts', [
            'label' => 'Imported ' . count($created) . ' ' . (count($created) === 1 ? 'post' : 'posts') . ' from ' . $format,
            'posts' => count($created),
            'redirects' => $redirects,
        ]);
        return ['created' => count($created), 'skipped' => $skipped, 'redirects' => $redirects, 'warnings' => array_slice(array_merge($this->warnings, $warnings), 0, 20)];
    }

    /**
     * The post to link as the same text in another language, or null to leave links alone.
     * Sneeze refuses two versions in one language by ending the request, so check first.
     *
     * @param list<array<string, mixed>> $posts
     */
    private function validTranslation(array $posts, int $id, string $lang, mixed $other): ?int
    {
        if ($other === null || $other === '' || (int) $other < 1 || $lang === '') {
            return null;
        }
        $target = $this->findById($posts, (int) $other);
        if ($target === null || (int) $target['id'] === $id || (string) $target['lang'] === $lang) {
            return null;
        }
        foreach ($posts as $post) {
            if ((int) $post['id'] !== $id && (int) $target['translation_group'] > 0 && (int) $post['translation_group'] === (int) $target['translation_group'] && (string) $post['lang'] === $lang) {
                return null;
            }
        }
        return (int) $other;
    }

    private function cleanAudio(string $path): string
    {
        $path = trim($path);
        return preg_match('#^(https?://|uploads/)[^\s<>"\']+$#i', $path) === 1 ? $path : '';
    }

    private function cleanPriority(mixed $value): string
    {
        if (!is_numeric($value) || (float) $value < 0 || (float) $value > 1) {
            return '';
        }
        return number_format((float) $value, 1, '.', '');
    }

    private function cleanLang(string $code): string
    {
        $code = strtolower(trim($code));
        return preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/', $code) === 1 ? $code : '';
    }

    private function cleanLink(string $url): string
    {
        $url = trim($url);
        return preg_match('#^https?://[^\s<>"\']+$#i', $url) === 1 ? $url : '';
    }

    /**
     * The body as visitors get it: heading anchors, table of contents, callouts, footnotes,
     * galleries, embeds and the progress bar, as the design options say.
     *
     * @param array<string, mixed> $options
     * @return array{html: string, toc: list<array<string, mixed>>}
     */
    private function decorateBody(PluginApi $api, string $html, array $options, array $post = []): array
    {
        $out = CmsContent::render($html, [
            'anchors' => !empty($options['post_anchors']) || $this->tocWanted,
            'toc' => (string) ($options['post_toc'] ?? 'off'),
            'toc_label' => (string) ($options['toc_label'] ?? 'Contents'),
            'toc_min' => (int) ($options['toc_min'] ?? 3),
            'progress' => !empty($options['post_progress']),
        ]);
        if (trim((string) ($post['password'] ?? '')) !== '') {
            $out['html'] = CmsContent::protect($out['html'], (string) $post['password']);
            $out['toc'] = [];
        } elseif ($post !== []) {
            $out['html'] .= $this->outsideHtml($api, $post, $options);
        }
        return $out;
    }

    private function forEditor(PluginApi $api, array $post): array
    {
        $post = $this->withSchedule($post);
        $post['body_editor'] = $this->studioImages($api, (string) ($post['body_html'] ?? ''));
        // The featured image as the studio serves it, for the thumbnail in the editor sidebar.
        $media = $this->mediaFor($api, (string) ($post['featured_image'] ?? ''));
        $post['featured_preview'] = (string) ($media['url'] ?? '');
        $post['address'] = !empty($post['file']) ? $api->publicPath(CmsPublish::postPath($post)) : '';
        $post['share_url'] = $post['share_token'] !== '' ? $api->publicPath((string) $post['page_slug'] . '.html') : '';
        return $post;
    }

    /**
     * Turn studio media URLs (http://…/api/media/file/12) back into the image's public
     * uploads/ path before a body is stored, so posts never depend on the studio.
     */
    private function libraryPaths(PluginApi $api, string $html): string
    {
        $pattern = '#(?:https?://[^\s"\'<>]*?)?/?(?:[^\s"\'<>]*?/)?api/media/file/(\d+)(?![\d])(?:\?[^\s"\'<>]*)?#';
        if (!preg_match_all($pattern, $html, $found)) {
            return $html;
        }
        $paths = [];
        $ids = array_values(array_unique(array_map('intval', $found[1])));
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($api->media(['ids' => $chunk, 'limit' => 500]) as $item) {
                $paths[(int) $item['id']] = (string) ($item['path'] ?? '');
            }
        }
        return (string) preg_replace_callback(
            $pattern,
            static fn (array $m): string => ($paths[(int) $m[1]] ?? '') !== '' ? $paths[(int) $m[1]] : $m[0],
            $html
        );
    }

    /**
     * A post as the list shows it: scheduled is true while its date is in the future.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function withSchedule(array $post): array
    {
        $post['scheduled'] = ($post['status'] ?? '') === 'published' && CmsPublish::isScheduled($post);
        return $post;
    }

    /**
     * The stored post for a form submission. With $preview, nothing is reserved: a new post
     * gets id 0 and a file name only for the preview.
     *
     * @param list<array<string, mixed>> $posts
     * @param array<string, mixed> $body
     * @return array<string, mixed> the record, or ['error' => message]
     */
    private function buildRecord(PluginApi $api, CmsStore $store, array $posts, array $body, bool $preview): array
    {
        $id = (int) ($body['id'] ?? 0);
        $previous = $id > 0 ? $this->findById($posts, $id) : null;
        if ($id > 0 && $previous === null) {
            return ['error' => 'Post not found'];
        }
        $title = trim((string) ($body['title'] ?? ''));
        if ($title === '') {
            return ['error' => 'title required'];
        }
        $slug = CmsStore::slugify((string) ($body['slug'] ?? ''), $title);
        foreach ($posts as $post) {
            if (!$preview && (string) ($post['slug'] ?? '') === $slug && (int) ($post['id'] ?? 0) !== $id) {
                return ['error' => 'Slug already in use'];
            }
        }

        // The post form sends HTML from the rich text editor. Markdown is still accepted from
        // older callers and for posts written before the editor.
        if (array_key_exists('body_html', $body) && is_string($body['body_html'])) {
            $bodyMarkdown = '';
            $bodyHtml = $api->cleanHtml($this->libraryPaths($api, $body['body_html']));
        } else {
            $bodyMarkdown = (string) ($body['body_markdown'] ?? '');
            $bodyHtml = $api->cleanHtml(CmsMarkdown::toHtml($bodyMarkdown));
        }

        $status = ($body['status'] ?? 'draft') === 'published' ? 'published' : 'draft';
        // Left empty, the excerpt, the featured image and the author fill themselves in; anything typed wins.
        // A password post never copies its text into lists, feeds or meta tags, so nothing is filled in for it.
        $locked = trim((string) ($body['password'] ?? '')) !== '';
        $excerpt = trim((string) ($body['excerpt'] ?? '')) ?: ($locked ? '' : CmsPublish::autoExcerpt($bodyHtml));
        $featured = trim((string) ($body['featured_image'] ?? '')) ?: ($locked ? '' : CmsPublish::firstImage($bodyHtml));
        $publishedAt = trim((string) ($body['published_at'] ?? ''));
        if ($publishedAt !== '') {
            // The form sends 2026-11-30T14:05 from a date picker; store 2026-11-30 14:05:00.
            $stamp = CmsPublish::timestamp($publishedAt);
            if ($stamp === null) {
                return ['error' => 'Published at is not a date'];
            }
            $publishedAt = date('Y-m-d H:i:s', $stamp);
        }
        $now = date('Y-m-d H:i:s');
        if (($status === 'published' || $preview) && $publishedAt === '') {
            $publishedAt = $now;
        }
        // The file name is fixed the first time a post goes live, so its URL never moves.
        // A scheduled post gets its name when its time comes (see nameLivePost).
        $file = trim((string) ($previous['file'] ?? ''));
        $live = $status === 'published' && !CmsPublish::isScheduled(['published_at' => $publishedAt]);
        if ($file === '' && ($live || $preview)) {
            $taken = [];
            foreach ($posts as $post) {
                if ((int) ($post['id'] ?? 0) !== $id && CmsPublish::postFile($post) !== '') {
                    $taken[] = CmsPublish::postFile($post);
                }
            }
            $file = CmsPublish::newPostFile($title, $publishedAt, $taken);
        }
        return [
            'id' => $id > 0 ? $id : 0,
            'legacy_id' => (int) ($previous['legacy_id'] ?? 0),
            'title' => $title,
            'slug' => $slug,
            'file' => $file === '' ? null : $file,
            'body_markdown' => $bodyMarkdown,
            'body_html' => $bodyHtml,
            'excerpt' => $excerpt,
            'featured_image' => $featured,
            'author_name' => trim((string) ($body['author_name'] ?? '')) ?: trim((string) ($previous['author_name'] ?? '')) ?: trim((string) ($api->user()['display_name'] ?? $api->user()['username'] ?? '')),
            'author_url' => trim((string) ($body['author_url'] ?? '')),
            'categories' => CmsStore::stringList($body['categories'] ?? []),
            'tags' => CmsStore::stringList($body['tags'] ?? []),
            'series' => mb_substr(trim((string) ($body['series'] ?? '')), 0, 120),
            'pinned' => !empty($body['pinned']) && $body['pinned'] !== 'false',
            'post_type' => in_array((string) ($body['post_type'] ?? ''), ['link', 'note'], true) ? (string) $body['post_type'] : 'article',
            'link_url' => $this->cleanLink((string) ($body['link_url'] ?? '')),
            'audio_url' => $this->cleanAudio((string) ($body['audio_url'] ?? '')),
            'audio_duration' => mb_substr(trim((string) ($body['audio_duration'] ?? '')), 0, 12),
            'episode' => max(0, (int) ($body['episode'] ?? 0)),
            'coauthors' => CmsStore::stringList($body['coauthors'] ?? []),
            'priority' => $this->cleanPriority($body['priority'] ?? ''),
            'password' => mb_substr(trim((string) ($body['password'] ?? '')), 0, 200),
            'share_token' => (string) ($previous['share_token'] ?? ''),
            'lang' => $this->cleanLang((string) ($body['lang'] ?? ($previous['lang'] ?? ''))),
            'translation_of' => $this->validTranslation($posts, $id, $this->cleanLang((string) ($body['lang'] ?? ($previous['lang'] ?? ''))), $body['translation_of'] ?? null),
            'status' => $status,
            'published_at' => $publishedAt === '' ? null : $publishedAt,
            'seo_title' => trim((string) ($body['seo_title'] ?? '')) ?: $title,
            'seo_description' => trim((string) ($body['seo_description'] ?? '')) ?: $excerpt,
            'og_image' => trim((string) ($body['og_image'] ?? '')) ?: $featured,
            'canonical_url' => trim((string) ($body['canonical_url'] ?? '')),
            'robots' => trim((string) ($body['robots'] ?? '')) ?: 'index,follow',
            'created_at' => (string) ($previous['created_at'] ?? $now),
            'updated_at' => $now,
            'updated_by' => (string) ($api->user()['username'] ?? ''),
        ];
    }

    /**
     * Move a post to the trash. It leaves the site at the next publish (its file becomes a
     * redirect to posts.html, as before) and can be restored for TRASH_DAYS days.
     */
    private function deletePost(PluginApi $api, CmsStore $store, int $id): array
    {
        $deleted = $id > 0 ? $this->findById($store->posts(), $id) : null;
        if ($deleted === null) {
            return $this->fail('Post not found');
        }
        $this->trashPosts($api, $store, [$id]);
        $api->audit('post_trashed', (string) $id, [
            'label' => 'Moved post “' . (string) ($deleted['title'] ?? $id) . '” to the trash',
            'post_id' => $id,
            'file' => !empty($deleted['file']) ? CmsPublish::postPath($deleted) : null,
        ]);
        return ['ok' => true, 'trashed' => true];
    }

    /**
     * @param list<int> $ids
     * @return int how many posts moved
     */
    private function trashPosts(PluginApi $api, CmsStore $store, array $ids): int
    {
        $ids = array_map('intval', $ids);
        $now = date('Y-m-d H:i:s');
        $moved = [];
        foreach ($store->posts() as $post) {
            if (in_array((int) $post['id'], $ids, true)) {
                $store->pages()->trashPost((int) $post['id'], $now);
                $moved[] = $post;
            }
        }
        if ($moved === []) {
            return 0;
        }
        $this->resetCaches();
        $builtin = $store->ensureBuiltin();
        foreach ($moved as $post) {
            $store->removeEntry((int) $builtin['id'], self::externalId($post));
        }
        $this->applyBindings($api, $store, (int) $builtin['id']);
        if (array_filter($moved, fn (array $p): bool => $p['page_status'] === 'published') !== []) {
            $this->syncPublication($api);
        }
        return count($moved);
    }

    /**
     * Bring a post back from the trash as a draft. It keeps its file name, so publishing it
     * again puts it back at its old address, unless another post took the name or the slug.
     */
    private function restorePost(PluginApi $api, CmsStore $store, int $id): array
    {
        $found = null;
        foreach ($store->trash() as $post) {
            if ((int) $post['id'] === $id) {
                $found = $post;
                break;
            }
        }
        if ($found === null) {
            return $this->fail('That post is not in the trash');
        }
        $api->restorePage($id);
        $api->setPageMeta($id, 'trashed_at', null);
        $api->setPageMeta($id, 'status', 'draft');
        $this->resetCaches();
        $restored = $store->pages()->find($id) ?? $found;
        $api->audit('post_restored', (string) $id, [
            'label' => 'Restored post “' . (string) ($found['title'] ?? $id) . '” from the trash as a draft',
            'post_id' => $id,
        ]);
        return ['post' => $this->forEditor($api, $restored)];
    }

    /**
     * Delete posts in the trash for good, with their revisions. $ids null empties the trash.
     *
     * @param list<int>|null $ids
     */
    private function purgeTrash(PluginApi $api, CmsStore $store, ?array $ids, string $reason = ''): int
    {
        $gone = [];
        foreach ($store->trash() as $post) {
            if ($ids === null || in_array((int) $post['id'], $ids, true)) {
                $store->pages()->purge((int) $post['id']);
                $gone[] = $post;
            }
        }
        if ($gone === []) {
            return 0;
        }
        $this->resetCaches();
        $titles = array_map(static fn (array $p): string => (string) ($p['title'] ?? ''), $gone);
        $api->audit('post_purged', count($gone) . ' posts', [
            'label' => ($reason !== '' ? $reason : 'Deleted for good: ') . '“' . implode('”, “', array_slice($titles, 0, 10)) . '”'
                . (count($titles) > 10 ? ' and ' . (count($titles) - 10) . ' more' : ''),
            'post_ids' => array_map(static fn (array $p): int => (int) ($p['id'] ?? 0), $gone),
        ]);
        return count($gone);
    }

    /** Posts that have been in the trash longer than TRASH_DAYS are deleted for good. */
    private function purgeExpiredTrash(PluginApi $api, CmsStore $store): void
    {
        $limit = time() - CmsStore::TRASH_DAYS * 86400;
        $expired = [];
        foreach ($store->trash() as $post) {
            $at = CmsPublish::timestamp($post['trashed_at'] ?? null);
            if ($at !== null && $at < $limit) {
                $expired[] = (int) ($post['id'] ?? 0);
            }
        }
        if ($expired !== []) {
            $this->purgeTrash($api, $store, $expired, 'Emptied from the trash after ' . CmsStore::TRASH_DAYS . ' days: ');
        }
    }

    /** @return list<array<string, mixed>> the trash for the post list, newest first, without bodies */
    private function trashList(CmsStore $store): array
    {
        $out = [];
        foreach ($store->trash() as $post) {
            $at = CmsPublish::timestamp($post['trashed_at'] ?? null) ?? time();
            unset($post['body_html'], $post['body_markdown']);
            $post['purge_at'] = date('Y-m-d H:i:s', $at + CmsStore::TRASH_DAYS * 86400);
            $out[] = $post;
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) ($b['trashed_at'] ?? ''), (string) ($a['trashed_at'] ?? '')));
        return $out;
    }

    /**
     * One action on several posts from the post list. publish and unpublish also publish the
     * site's post files, since that is what the person asked for; the other actions only save,
     * like editing a post does.
     *
     * @param array<string, mixed> $body {ids: list<int>, action: string, value?: string}
     */
    private function bulk(PluginApi $api, CmsStore $store, array $body): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($body['ids'] ?? [])))));
        $action = (string) ($body['action'] ?? '');
        $value = trim((string) ($body['value'] ?? ''));
        if ($ids === []) {
            return $this->fail('Pick at least one post');
        }
        if (in_array($action, ['restore', 'purge'], true)) {
            $done = 0;
            if ($action === 'purge') {
                $done = $this->purgeTrash($api, $store, $ids);
            } else {
                foreach ($ids as $id) {
                    $done += isset($this->restorePost($api, $store, $id)['post']) ? 1 : 0;
                }
            }
            return ['ok' => true, 'changed' => $done, 'published' => false];
        }
        if ($action === 'trash') {
            $titles = [];
            foreach ($store->posts() as $post) {
                if (in_array((int) ($post['id'] ?? 0), $ids, true)) {
                    $titles[] = (string) ($post['title'] ?? '');
                }
            }
            $moved = $this->trashPosts($api, $store, $ids);
            $api->audit('posts_bulk', 'trash', [
                'label' => 'Moved ' . $moved . ' ' . ($moved === 1 ? 'post' : 'posts') . ' to the trash',
                'action' => 'trash',
                'post_ids' => $ids,
                'titles' => array_slice($titles, 0, 20),
            ]);
            return ['ok' => true, 'changed' => $moved, 'published' => false];
        }
        $labels = [
            'publish' => 'Published',
            'unpublish' => 'Unpublished',
            'pin' => 'Pinned',
            'unpin' => 'Unpinned',
            'add_tag' => 'Tagged',
            'remove_tag' => 'Removed a tag from',
            'set_category' => 'Set the category of',
            'add_category' => 'Added a category to',
            'set_series' => 'Set the series of',
        ];
        if (!isset($labels[$action])) {
            return $this->fail('Unknown action');
        }
        if (in_array($action, ['add_tag', 'remove_tag', 'set_category', 'add_category'], true) && $value === '') {
            return $this->fail('Type a tag or category name first');
        }
        $now = date('Y-m-d H:i:s');
        $user = (string) ($api->user()['username'] ?? '');
        $posts = $store->posts();
        $changed = [];
        $wasLive = false;
        foreach ($posts as &$post) {
            if (!in_array((int) ($post['id'] ?? 0), $ids, true)) {
                continue;
            }
            $before = $post;
            $live = ($post['status'] ?? '') === 'published' && !CmsPublish::isScheduled($post);
            switch ($action) {
                case 'publish':
                    $post['status'] = 'published';
                    if (trim((string) ($post['published_at'] ?? '')) === '') {
                        $post['published_at'] = $now;
                    }
                    break;
                case 'unpublish':
                    $post['status'] = 'draft';
                    break;
                case 'pin':
                case 'unpin':
                    $post['pinned'] = $action === 'pin';
                    break;
                case 'add_tag':
                    $post['tags'] = CmsStore::stringList(array_merge((array) ($post['tags'] ?? []), CmsStore::stringList($value)));
                    break;
                case 'remove_tag':
                    $drop = array_map([CmsPublish::class, 'termSlug'], CmsStore::stringList($value));
                    $post['tags'] = array_values(array_filter(
                        CmsStore::stringList($post['tags'] ?? []),
                        static fn (string $t): bool => !in_array(CmsPublish::termSlug($t), $drop, true)
                    ));
                    break;
                case 'set_category':
                    $post['categories'] = CmsStore::stringList($value);
                    break;
                case 'add_category':
                    $post['categories'] = CmsStore::stringList(array_merge((array) ($post['categories'] ?? []), CmsStore::stringList($value)));
                    break;
                case 'set_series':
                    $post['series'] = mb_substr($value, 0, 120);
                    break;
            }
            if (CmsStore::revisionFields($before) === CmsStore::revisionFields($post)) {
                continue;
            }
            $post['updated_at'] = $now;
            $post['updated_by'] = $user;
            $changed[] = (string) ($post['title'] ?? '');
            $wasLive = $wasLive || $live;
        }
        unset($post);
        if ($changed !== []) {
            // Each changed post is saved to its page; Sneeze keeps the version before in its history.
            $store->savePosts($posts);
            $this->resetCaches();
            $this->syncBuiltinEntries($api);
        }
        $count = count($changed);
        $published = false;
        if ($count > 0 && ($action === 'publish' || ($action === 'unpublish' && $wasLive))) {
            $this->syncPublication($api);
            $published = true;
        }
        $api->audit('posts_bulk', $action, [
            'label' => $labels[$action] . ' ' . $count . ' ' . ($count === 1 ? 'post' : 'posts') . ($value !== '' ? ' (' . $value . ')' : ''),
            'action' => $action,
            'value' => $value,
            'post_ids' => $ids,
            'titles' => array_slice($changed, 0, 20),
        ]);
        return ['ok' => true, 'changed' => $count, 'published' => $published, 'warnings' => $this->warnings];
    }

    /** @param array<string, mixed> $post */
    private function syncPostEntry(CmsStore $store, array $post, string $now): void
    {
        $builtin = $store->ensureBuiltin();
        $sourceId = (int) $builtin['id'];
        $externalId = self::externalId($post);
        if (($post['status'] ?? '') !== 'published' || CmsPublish::isScheduled($post)) {
            $store->removeEntry($sourceId, $externalId);
            return;
        }
        $store->upsertEntry($sourceId, $externalId, ['id' => $externalId] + CmsPublish::entryPayload($post), $now);
    }

    /** @param array<string, mixed> $body */
    private function saveSource(CmsStore $store, array $body): array
    {
        $name = trim((string) ($body['name'] ?? ''));
        if ($name === '') {
            return $this->fail('name required');
        }
        $id = (int) ($body['id'] ?? 0);
        $sources = $store->sources();
        if ($id > 0) {
            $updated = null;
            foreach ($sources as &$source) {
                if ((int) ($source['id'] ?? 0) !== $id) {
                    continue;
                }
                if (($source['adapter'] ?? '') === 'builtin_posts') {
                    $source['name'] = $name;
                    $updated = $source;
                    break;
                }
                $config = $this->sourceConfig($body);
                if (isset($config['error'])) {
                    return $this->fail((string) $config['error']);
                }
                $source['name'] = $name;
                $source['adapter'] = 'http_json';
                $source['config'] = $config;
                $updated = $source;
                break;
            }
            unset($source);
            if ($updated === null) {
                return $this->fail('Source not found');
            }
            $store->saveSources($sources);
            return ['source' => $updated];
        }
        if (($body['adapter'] ?? '') === 'builtin_posts') {
            return $this->fail('The built-in posts source already exists');
        }
        $config = $this->sourceConfig($body);
        if (isset($config['error'])) {
            return $this->fail((string) $config['error']);
        }
        $source = [
            'id' => $store->allocateSourceId(),
            'name' => $name,
            'adapter' => 'http_json',
            'config' => $config,
            'last_synced_at' => null,
            'last_error' => null,
        ];
        $sources[] = $source;
        $store->saveSources($sources);
        return ['source' => $source];
    }

    private function deleteSource(CmsStore $store, int $id): array
    {
        $source = $this->findById($store->sources(), $id);
        if ($source === null) {
            return $this->fail('Source not found');
        }
        if (($source['adapter'] ?? '') === 'builtin_posts') {
            return $this->fail('Cannot delete the built-in posts source');
        }
        $sources = [];
        foreach ($store->sources() as $row) {
            if ((int) ($row['id'] ?? 0) !== $id) {
                $sources[] = $row;
            }
        }
        $store->saveSources($sources);
        $store->removeSourceEntries($id);
        return ['ok' => true];
    }

    private function syncSource(PluginApi $api, CmsStore $store, int $id): array
    {
        $source = $this->findById($store->sources(), $id);
        if ($source === null) {
            return $this->fail('Source not found');
        }
        $now = date('Y-m-d H:i:s');
        if (($source['adapter'] ?? '') === 'builtin_posts') {
            $rows = [];
            foreach ($this->publishedPosts($store->posts()) as $post) {
                $rows[] = [
                    'external_id' => self::externalId($post),
                    'data' => ['id' => self::externalId($post)] + CmsPublish::entryPayload($post),
                ];
            }
            $store->replaceSourceEntries($id, $rows, $now);
            $this->markSynced($store, $id, $now, null);
            $applied = $this->applyBindings($api, $store, $id);
            return [
                'ok' => true,
                'fetched' => count($rows),
                'applied' => $applied,
                'entries' => CmsSync::entriesFor($store->entries(), $id),
            ];
        }

        $config = is_array($source['config'] ?? null) ? $source['config'] : [];
        $fetched = CmsSync::fetch(trim((string) ($config['url'] ?? '')));
        if (!$fetched['ok']) {
            $this->markSynced($store, $id, null, (string) $fetched['error']);
            return $this->fail((string) $fetched['error']);
        }
        $mapped = CmsSync::mapPayload($fetched['payload'], $config);
        if (!$mapped['ok']) {
            $this->markSynced($store, $id, null, (string) $mapped['error']);
            return $this->fail((string) $mapped['error']);
        }
        foreach ($mapped['items'] as $item) {
            $store->upsertEntry($id, $item['external_id'], $item['data'], $now);
        }
        $this->markSynced($store, $id, $now, null);
        $applied = $this->applyBindings($api, $store, $id);
        return [
            'ok' => true,
            'fetched' => count($mapped['items']),
            'applied' => $applied,
            'entries' => CmsSync::entriesFor($store->entries(), $id),
        ];
    }

    private function markSynced(CmsStore $store, int $id, ?string $syncedAt, ?string $error): void
    {
        $sources = $store->sources();
        foreach ($sources as &$source) {
            if ((int) ($source['id'] ?? 0) !== $id) {
                continue;
            }
            if ($error === null) {
                $source['last_synced_at'] = $syncedAt;
            }
            $source['last_error'] = $error;
            break;
        }
        unset($source);
        $store->saveSources($sources);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function sourceConfig(array $body): array
    {
        $config = $body['config'] ?? [];
        if (!is_array($config) || ($config !== [] && array_is_list($config))) {
            return ['error' => 'config must be an object'];
        }
        $mapping = $config['mapping'] ?? [];
        if (!is_array($mapping) || ($mapping !== [] && array_is_list($mapping))) {
            return ['error' => 'mapping must be an object'];
        }
        $url = trim((string) ($config['url'] ?? ''));
        $error = CmsSync::urlError($url);
        if ($error !== null) {
            return ['error' => $error];
        }
        $clean = [];
        foreach ($mapping as $field => $path) {
            if (!is_string($field) || ($path !== null && !is_scalar($path))) {
                return ['error' => 'mapping must be an object'];
            }
            $clean[$field] = $path === null ? '' : (string) $path;
        }
        return [
            'url' => $url,
            'list_path' => trim((string) ($config['list_path'] ?? '')),
            'id_path' => trim((string) ($config['id_path'] ?? '')) ?: 'id',
            'mapping' => $clean,
        ];
    }

    private function applyBindings(PluginApi $api, CmsStore $store, int $sourceId): int
    {
        $applied = 0;
        $entries = $store->entries();
        foreach ($api->pages() as $page) {
            if (!is_array($page) || !isset($page['id'])) {
                continue;
            }
            $full = $api->page((int) $page['id']);
            $tree = is_array($full['blocks'] ?? null) ? $full['blocks'] : [];
            $changed = false;
            $tree = $this->mergeBindings($tree, $entries, $sourceId, $changed, $applied);
            if ($changed) {
                $api->saveBlocks((int) $page['id'], $tree);
            }
        }
        return $applied;
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    private function mergeBindings(array $nodes, array $entries, int $sourceId, bool &$changed, int &$applied): array
    {
        foreach ($nodes as &$node) {
            if (!is_array($node)) {
                continue;
            }
            $data = is_array($node['data'] ?? null) ? $node['data'] : [];
            $cms = is_array($data['_cms'] ?? null) ? $data['_cms'] : null;
            $slug = (string) ($node['block_type']['slug'] ?? '');
            if ($cms !== null && (int) ($cms['source_id'] ?? 0) === $sourceId) {
                $key = $cms['entry_key'] ?? null;
                $isList = CmsStore::isListSlug($slug) || $key === null || $key === '';
                if (!$isList) {
                    $entry = CmsSync::findEntry($entries, $sourceId, (string) $key);
                    if ($entry !== null) {
                        $merged = array_merge($data, is_array($entry['data'] ?? null) ? $entry['data'] : []);
                        $merged['_cms'] = $cms;
                        if ($this->persistedData($node, $data) != $this->persistedData($node, $merged)) {
                            $node['data'] = $merged;
                            $changed = true;
                            $applied++;
                        }
                    }
                }
            }
            if (isset($node['children']) && is_array($node['children'])) {
                $node['children'] = $this->mergeBindings($node['children'], $entries, $sourceId, $changed, $applied);
            }
        }
        unset($node);
        return $nodes;
    }

    /**
     * Fields saveBlocks will keep. Extra entry keys must not force a rewrite.
     *
     * @param array<string, mixed> $node
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function persistedData(array $node, array $data): array
    {
        $names = [];
        $fields = $node['block_type']['schema']['fields'] ?? null;
        if (is_array($fields)) {
            foreach ($fields as $field) {
                if (is_array($field) && ($field['name'] ?? '') !== '') {
                    $names[] = (string) $field['name'];
                }
            }
        }
        if ($names === []) {
            return $data;
        }
        $out = [];
        foreach ($names as $name) {
            if (array_key_exists($name, $data)) {
                $out[$name] = $data[$name];
            }
        }
        $out['_cms'] = is_array($data['_cms'] ?? null) ? $data['_cms'] : null;
        return $out;
    }

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string, mixed>|null Unsaved layout options while the Design tab previews. */
    private ?array $previewDesign = null;

    /** @var list<array<string, mixed>>|null Posts the Design tab previews with. */
    private ?array $previewPosts = null;

    /** @var array<string, mixed>|null An unsaved post the post form previews. */
    private ?array $previewPost = null;

    /**
     * Sneeze's page-ready and privacy hooks: the CMS's own findings and disclosures. A failure
     * here never blocks a publish.
     */
    private function registerPreflight(PluginApi $api): void
    {
        // The blog index and term pages come from generatedPages(), so core checks them itself.
        // Post pages are real Sneeze pages, so core already checks them too.
        $this->guardedFilter($api, 'preflight.findings', function (mixed $value) use ($api): mixed {
            $posts = $this->publishedPosts((new CmsStore($api))->posts());
            return CmsPreflight::appendFindings($value, CmsPreflight::findings($posts, in_array('feed.xml', $this->writtenPaths($api), true)));
        });
        $this->guardedFilter($api, 'privacy.disclosures', function (mixed $value, array $context) use ($api): mixed {
            $page = is_array($context['page'] ?? null) ? $context['page'] : [];
            $post = null;
            if ((int) ($page['id'] ?? 0) > 0) {
                $found = (new CmsStore($api))->pages()->find((int) $page['id']);
                $post = is_array($found) ? $found : null;
            }
            return CmsPreflight::appendDisclosures($value, CmsPreflight::disclosures($this->design($api), $post, $this->hostSetting($api, 'plausible_host') ?: 'plausible.io'));
        });
    }

    /** API 7: generated pages, health check, and the scheduler hooks. */
    private function registerGenerated(PluginApi $api): void
    {
        $api->generatedPages(function () use ($api): array {
            try {
                // Fresh on every publish and scheduler run, so a changed post shows.
                $this->generatedDocs = null;
                return $this->generatedDocuments($api);
            } catch (Throwable $e) {
                $api->log('error', 'Blog index and term pages were not generated: ' . $e->getMessage());
                return [];
            }
        });
        $api->healthCheck(function () use ($api): mixed {
            $template = $this->templateBySlug($api, 'posts');
            if (!is_array($template)) {
                return ['status' => 'warn', 'message' => 'The Posts template is missing, so the blog index is not generated. Disable and enable the plugin to recreate it.'];
            }
            if ($this->hostPageOwns($api, 'posts')) {
                return ['status' => 'warn', 'message' => 'A page with slug "posts" publishes posts.html, so the CMS leaves the blog index to it.'];
            }
            return true;
        });
    }

    private function guardedFilter(PluginApi $api, string $hook, callable $listener): void
    {
        try {
            $api->filter($hook, function (mixed $value, array $context = []) use ($listener): mixed {
                try {
                    return $listener($value, $context);
                } catch (\Throwable) {
                    return $value;
                }
            });
        } catch (\Throwable) {
            // This Sneeze does not know the hook.
        }
    }

    /**
     * The pages that have no page row: the blog index and one page per tag, category and
     * author. generatedPages() hands them to Sneeze, which writes them, lists them in the
     * sitemap, search and llms.txt, checks them in Publish all and deploys them.
     *
     * @return list<array<string, mixed>>
     */
    private function generatedDocuments(PluginApi $api): array
    {
        if ($this->generatedDocs !== null) {
            return $this->generatedDocs;
        }
        $template = $this->templateBySlug($api, 'posts');
        $markup = is_array($template) ? (string) ($template['html'] ?? '') : '';
        $templateId = is_array($template) ? (int) ($template['id'] ?? 0) : 0;
        if ($templateId <= 0) {
            return $this->generatedDocs = [];
        }
        $listed = $this->listedPosts($api);
        $withSection = fn (array $items): string => CmsPublish::usesContentSlot($markup) ? CmsPublish::indexSection($this->withHrefs($api, $items)) : '';
        $docs = [];
        if (!$this->hostPageOwns($api, 'posts')) {
            $page = $this->indexPage($api);
            $docs[] = [
                'slug' => CmsPreflight::slugOfPath(CmsPublish::INDEX_PATH),
                'title' => (string) $page['title'],
                'description' => (string) $page['seo_description'],
                'priority' => 0.7,
                'changefreq' => 'daily',
                'lastmod' => $this->lastmod($listed[0]['updated_at'] ?? $listed[0]['published_at'] ?? ''),
                'html' => $api->compileDocument([
                    'template_id' => $templateId,
                    'page' => $page,
                    'content' => $withSection(CmsPublish::pinnedFirst($listed)),
                ]),
            ];
        }
        if ($this->design($api)['taxonomy_pages']) {
            foreach (CmsPublish::termKinds($this->design($api)) as $kind) {
                foreach (CmsPublish::terms($listed, $kind) as $name) {
                    $page = $this->termPage($api, $kind, $name);
                    $matching = CmsPublish::withTerm($listed, $kind, $name);
                    $docs[] = [
                        'slug' => CmsPreflight::slugOfPath(CmsPublish::termPath($kind, $name)),
                        'title' => (string) $page['title'],
                        'description' => (string) $page['seo_description'],
                        'priority' => 0.4,
                        'changefreq' => 'weekly',
                        'lastmod' => $this->lastmod($matching[0]['updated_at'] ?? $matching[0]['published_at'] ?? ''),
                        'html' => $api->compileDocument([
                            'template_id' => $templateId,
                            'page' => $page,
                            'content' => $withSection(CmsPublish::pinnedFirst($matching)),
                        ]),
                    ];
                }
            }
        }
        return $this->generatedDocs = $docs;
    }

    /** @var list<array<string, mixed>>|null Generated documents, this request. */
    private ?array $generatedDocs = null;

    /** Site paths of the generated pages, for the cleanup that retires older files. @return list<string> */
    private function generatedPaths(PluginApi $api): array
    {
        return array_map(static fn (array $doc): string => $doc['slug'] . '.html', $this->generatedDocuments($api));
    }

    /**
     * Write every published post to posts/{file}.html, then posts/index.json, posts.html,
     * a redirect at the old posts/index.html, feed.xml, and a page and feed for each tag and
     * category. Files of posts that are no longer published become redirects to posts.html.
     * Everything written is a plain static file, so it keeps working when the sneeze/ folder
     * is removed.
     */
    private function publishStatic(PluginApi $api): void
    {
        $this->resetCaches();
        $this->ensureTemplate($api);
        $posts = $this->publishedPosts((new CmsStore($api))->posts());
        $this->rememberWritten($api, $posts);
        $written = [];
        $write = static function (string $path, string $content) use ($api, &$written): void {
            $api->writeSiteFile($path, $content);
            $api->declareOutput($path);
            $written[] = $path;
        };
        // Post pages are Sneeze pages now; Sneeze writes them. The CMS writes the lists around them.

        // posts.html and the tag, category and author pages come from generatedPages().
        // The json, and the feed also list hand-made files found in posts/.
        $listed = $this->listedPosts($api);
        // Pinned posts lead every list; feeds, older and newer, and related posts stay by date.
        $write(CmsPublish::JSON_PATH, CmsPublish::postsJson($this->jsonItems($api, CmsPublish::pinnedFirst($listed)), date('c')));

        if ($this->hostPageOwns($api, 'posts')) {
            $this->warnings[] = 'A page with slug "posts" already publishes posts.html, so the CMS left it alone.';
        }
        if (!$this->hostPageOwns($api, 'posts/index')) {
            $write('posts/index.html', CmsPublish::redirectHtml($api->publicPath(CmsPublish::INDEX_PATH)));
        }
        $write('feed.xml', $this->feed($api, $listed));
        $podcast = $this->podcastXml($api, $listed);
        if ($podcast !== null) {
            $write('podcast.xml', $podcast);
        }

        // A feed for each tag and category (their pages come from generatedPages()).
        if ($this->design($api)['taxonomy_pages']) {
            foreach (CmsPublish::termKinds($this->design($api)) as $kind) {
                foreach (CmsPublish::terms($listed, $kind) as $name) {
                    $write(CmsPublish::termFeedPath($kind, $name), $this->feed($api, CmsPublish::withTerm($listed, $kind, $name), $this->termHeading($api, $kind, $name), CmsPublish::termFeedPath($kind, $name)));
                }
            }
        }

        $this->retireStale($api, $written);
        // Pages on the list now, so a page taken off it later still refreshes the blocks.
        $listedIds = $this->listedPageIds($api);
        if ($listedIds !== array_map('intval', (array) $api->option('listed_page_ids', []))) {
            $api->setOption('listed_page_ids', $listedIds);
        }
    }


    /**
     * Files the CMS wrote before but not this time. An old post page or tag page becomes a
     * redirect to posts.html, so links to it keep working. An old tag feed is removed.
     *
     * @param list<string> $written
     */
    private function retireStale(PluginApi $api, array $written): void
    {
        $known = $this->writtenPaths($api);
        foreach ((array) $api->option('written_files', []) as $name) {
            $known[] = 'posts/' . (string) $name . '.html';
        }
        $current = array_flip($written);
        // The index and term pages are Sneeze's now (generatedPages()); never turn them into redirects.
        foreach ($this->generatedPaths($api) as $path) {
            $current[$path] = true;
        }
        // Post pages and their old addresses belong to Sneeze now (its publisher and redirects).
        $store = new CmsStore($api);
        foreach ([...$store->posts(), ...$store->trash()] as $post) {
            if (CmsPublish::postFile($post) !== '') {
                $current['posts/' . CmsPublish::postFile($post) . '.html'] = true;
            }
        }
        $redirect = CmsPublish::redirectHtml($api->publicPath(CmsPublish::INDEX_PATH));
        $keep = [];
        foreach (array_unique($known) as $path) {
            if (isset($current[$path])) {
                continue;
            }
            if ($path === 'podcast.xml') {
                $api->removeSiteFile($path);
                continue;
            }
            if (CmsPublish::isRetirable($path) && !$this->hostPageOwns($api, (string) preg_replace('/\.(html|xml)$/', '', $path))) {
                if (str_ends_with($path, '.xml')) {
                    $api->removeSiteFile($path);
                    continue;
                }
                try {
                    $existing = $api->readSiteFile($path);
                } catch (Throwable) {
                    $existing = '';
                }
                if ($existing !== null && $existing !== $redirect) {
                    $api->writeSiteFile($path, $redirect);
                }
                if ($existing === null) {
                    // Someone removed it by hand. Leave it gone.
                    continue;
                }
            }
            $keep[] = $path;
        }
        $next = array_values(array_unique(array_merge($keep, $written)));
        sort($next);
        if ($next !== $this->writtenPaths($api)) {
            $api->setOption(self::WRITTEN_PATHS, $next);
        }
    }

    /**
     * Posts with href set for the server-rendered list.
     *
     * @param list<array<string, mixed>> $posts
     * @return list<array<string, mixed>>
     */
    private function withHrefs(PluginApi $api, array $posts): array
    {
        $out = [];
        foreach ($posts as $post) {
            $post['href'] = $api->publicPath(CmsPublish::postPath($post));
            $out[] = $post;
        }
        return $out;
    }

    /** @return array<string, mixed> Saved layout options, or the unsaved ones the Design tab previews. */
    private function design(PluginApi $api): array
    {
        return $this->previewDesign ?? CmsDesign::clean($api->option('design', []));
    }



    /** Rebuild the built-in source's cached entries from the posts that are live now. */
    private function syncBuiltinEntries(PluginApi $api): void
    {
        $store = new CmsStore($api);
        $builtin = $store->ensureBuiltin();
        $id = (int) $builtin['id'];
        $rows = [];
        foreach ($this->publishedPosts($store->posts()) as $post) {
            $rows[] = ['external_id' => self::externalId($post), 'data' => ['id' => self::externalId($post)] + CmsPublish::entryPayload($post)];
        }
        $now = date('Y-m-d H:i:s');
        $store->replaceSourceEntries($id, $rows, $now);
        $this->markSynced($store, $id, $now, null);
        $this->applyBindings($api, $store, $id);
    }

    /** @var list<array<string, mixed>>|null Hand-made posts found in posts/ this request. */
    private ?array $scanned = null;

    /**
     * CMS posts and hand-made files in posts/, newest first.
     *
     * @return list<array<string, mixed>>
     */
    private function listedPosts(PluginApi $api): array
    {
        return $this->sortedPosts(array_merge(
            $this->publishedPosts((new CmsStore($api))->posts()),
            $this->scanPostFiles($api),
            $this->listedPages($api)
        ));
    }

    /**
     * HTML files in posts/ that the CMS did not write, found with listSiteFiles and read with
     * readSiteFile.
     *
     * @return list<array<string, mixed>>
     */
    private function scanPostFiles(PluginApi $api): array
    {
        if ($this->scanned !== null) {
            return $this->scanned;
        }
        $this->scanned = [];
        $excluded = $this->cmsFileNames($api);
        $siteUrl = static fn (string $path): string => $api->publicPath($path);
        foreach ($api->listSiteFiles('posts') as $item) {
            $basename = (string) ($item['name'] ?? '');
            if (($item['type'] ?? '') !== 'file' || !CmsScan::isCandidate($basename, $excluded) || (int) ($item['size'] ?? 0) > CmsScan::MAX_BYTES) {
                continue;
            }
            try {
                $html = (string) $api->readSiteFile('posts/' . $basename);
            } catch (Throwable) {
                continue;
            }
            if (CmsScan::looksLikeCmsOutput($html)) {
                continue;
            }
            $post = CmsScan::parse($html, $basename, (int) ($item['modified'] ?? time()), $siteUrl);
            if ($post !== null) {
                $this->scanned[] = $post;
            }
        }
        return $this->scanned;
    }

    /**
     * File names (without .html) under posts/ that belong to the CMS: every file it has
     * written, and the file name and slug of every post it has, published or not.
     *
     * @return list<string>
     */
    private function cmsFileNames(PluginApi $api): array
    {
        $names = [];
        foreach ((array) $api->option('written_files', []) as $name) {
            $names[] = (string) $name;
        }
        $store = new CmsStore($api);
        foreach (array_merge($store->posts(), $store->trash()) as $post) {
            $names[] = CmsPublish::postFile($post);
            $names[] = (string) ($post['slug'] ?? '');
        }
        return array_values(array_unique(array_filter($names, static fn (string $n): bool => $n !== '')));
    }

    /** @param list<array<string, mixed>> $posts */
    private function rememberWritten(PluginApi $api, array $posts): void
    {
        $written = array_map('strval', (array) $api->option('written_files', []));
        $next = $written;
        foreach ($posts as $post) {
            $next[] = CmsPublish::postFile($post);
        }
        $next = array_values(array_unique(array_filter($next)));
        if ($next !== $written) {
            $api->setOption('written_files', $next);
        }
    }

    /**
     * Rows for posts/index.json. Image URLs go through the host media pipeline, so a small
     * image is inlined and a large one is copied into the published asset folder.
     *
     * @param list<array<string, mixed>> $posts
     * @return list<array<string, mixed>>
     */
    private function jsonItems(PluginApi $api, array $posts): array
    {
        $items = [];
        $images = [];
        $options = $this->design($api);
        foreach ($posts as $i => $post) {
            $items[$i] = $this->itemFor($api, $post, $options);
            // Plain text for the search box on posts.html, kept short so the json stays small.
            $items[$i]['text'] = mb_substr(CmsPublish::plainText($post), 0, self::SEARCH_TEXT_CHARS);
            // Hand-made posts already point at public URLs; CMS images go through the media pipeline.
            if ($items[$i]['image'] !== '' && ($post['source'] ?? 'cms') !== 'file') {
                $images[$i] = $items[$i]['image'];
            }
        }
        $details = [];
        $resolved = $this->resolveImages($api, $images, $details);
        foreach ($items as $i => $item) {
            if (isset($resolved[$i])) {
                $items[$i]['image'] = $resolved[$i];
            }
            // The focal point (object-position), srcset, and the crops' <source>s, so the list
            // posts.html draws from the json shows images as the server-rendered list does.
            if (isset($details[$i])) {
                if ($details[$i]['style'] !== '') {
                    $items[$i]['image_style'] = $details[$i]['style'];
                }
                if ($details[$i]['srcset'] !== '') {
                    $items[$i]['image_srcset'] = $details[$i]['srcset'];
                    $items[$i]['image_sizes'] = $details[$i]['sizes'];
                }
                if ($details[$i]['sources'] !== []) {
                    $items[$i]['image_sources'] = $details[$i]['sources'];
                }
            }
        }
        return array_values($items);
    }

    /**
     * @param array<int, string> $images
     * @param array<int, array<string, mixed>> $details filled with CmsPublish::resolvedImageDetails() by the same keys
     * @return array<int, string> absolute or data: URLs by the same keys
     */
    private function resolveImages(PluginApi $api, array $images, array &$details = []): array
    {
        if ($images === []) {
            return [];
        }
        $content = '';
        foreach ($images as $i => $src) {
            $content .= '<img data-cms-i="' . $i . '" src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" alt="">';
        }
        // A root-level slug, so relative media paths come back relative to the site root.
        $html = $api->compileDocument([
            'template' => ['html' => '<!DOCTYPE html><html><head><title>media</title></head><body>{{slot:content}}</body></html>'],
            'page' => ['title' => 'media', 'slug' => 'cms-media', 'header_mode' => 'none', 'footer_mode' => 'none'],
            'content' => $content,
        ]);
        $public = static fn (string $url): string => preg_match('#^(data:|[a-z][a-z0-9+.-]*://|/)#i', $url) ? $url : $api->publicPath($url);
        $out = [];
        foreach (CmsPublish::resolvedImages($html) as $i => $url) {
            if (!isset($images[$i]) || $url === '') {
                continue;
            }
            $out[$i] = $public($url);
        }
        $details = CmsPublish::resolvedImageDetails($html, $public);
        return $out;
    }

    /** True when a page that is not archived publishes {slug}.html itself. */
    /** The ordinary page with slug "posts" that publishes posts.html, or null. @return array<string, mixed>|null */
    private function postsPage(PluginApi $api): ?array
    {
        foreach ($api->pages() as $page) {
            if (is_array($page) && ($page['archived_at'] ?? null) === null && trim((string) ($page['slug'] ?? ''), '/') === 'posts') {
                return $page;
            }
        }
        return null;
    }

    /**
     * The page that publishes posts.html: found, or created with a Posts list, Pagination and a Tag cloud.
     *
     * @return array{id: int, created: bool, status: string}
     */
    private function ensurePostsPage(PluginApi $api): array
    {
        $page = $this->postsPage($api);
        if ($page !== null) {
            return ['id' => (int) $page['id'], 'created' => false, 'status' => (string) ($page['status'] ?? 'draft')];
        }
        $types = [];
        foreach ($api->blockTypes() as $type) {
            $types[CmsBlocks::kind((string) ($type['slug'] ?? '')) ?? ''] = (int) ($type['id'] ?? 0);
        }
        $blocks = [];
        foreach ([
            [CmsBlocks::POSTS_LIST, ['heading' => 'Posts', 'count' => 10, 'paginate' => 'Yes']],
            [CmsBlocks::PAGINATION, []],
            [CmsBlocks::TAG_CLOUD, ['heading' => 'Topics', 'kind' => 'Tags', 'counts' => 'Yes']],
        ] as [$kind, $data]) {
            if (($types[$kind] ?? 0) > 0) {
                $blocks[] = ['block_type_id' => $types[$kind], 'data' => $data];
            }
        }
        if ($blocks === []) {
            throw new RuntimeException('The post blocks are not installed. Disable and enable the plugin, then try again.');
        }
        $page = $api->createPage(['title' => 'Posts', 'slug' => 'posts', 'blocks' => $blocks]);
        $this->resetCaches();
        // createPage() leaves a draft: publish it now. The publish.finished listener writes posts.html again if needed.
        $api->publish((int) $page['id']);
        $this->resetCaches();
        $this->republishPostsPage($api);
        $api->audit('posts_page_created', 'posts');
        return ['id' => (int) $page['id'], 'created' => true, 'status' => 'published'];
    }

    /**
     * Sneeze removes the old generated posts.html after it has written the page that replaces it, so the
     * first publish of a page with slug "posts" can leave no file. Publish that page again when it is missing.
     */
    private function republishPostsPage(PluginApi $api): void
    {
        if ($this->rebuilding) {
            return;
        }
        $page = $this->postsPage($api);
        if ($page === null || ($page['status'] ?? '') !== 'published' || $api->readSiteFile(CmsPublish::INDEX_PATH) !== null) {
            return;
        }
        $this->rebuilding = true;
        try {
            $api->rebuildPages(['ids' => [(int) $page['id']]]);
        } catch (Throwable $e) {
            $this->warnings[] = 'posts.html was not written again: ' . $e->getMessage();
        } finally {
            $this->rebuilding = false;
        }
    }

    private function hostPageOwns(PluginApi $api, string $slug): bool
    {
        // Posts are pages too, but pages() leaves their kind out unless asked.
        foreach ([...$api->pages(), ...$api->pages(['kind' => CmsPosts::KIND])] as $page) {
            if (is_array($page) && ($page['archived_at'] ?? null) === null && trim((string) ($page['slug'] ?? ''), '/') === $slug) {
                return true;
            }
        }
        return false;
    }

    /**
     * Post fields for the Post template, and the list for the Posts template on posts.html
     * and the tag and category pages. Other documents are left alone.
     *
     * @param array<string, mixed> $value
     * @return array<string, mixed>
     */
    private function augmentCompileContext(PluginApi $api, array $value, array $source = []): array
    {
        $page = is_array($value['page'] ?? null) ? $value['page'] : [];
        $slug = (string) ($page['slug'] ?? '');
        $isPostPage = ($source['page_kind'] ?? '') === CmsPosts::KIND && (int) ($source['id'] ?? 0) > 0;
        if (!$isPostPage && $slug !== 'posts' && !str_starts_with($slug, 'posts/')) {
            return $value;
        }
        $options = $this->design($api);
        $value['cms'] = $options;
        $value['cms']['posts_url'] = $api->publicPath(CmsPublish::INDEX_PATH);
        $preview = $this->previewDesign !== null;
        $listed = $this->previewPosts ?? $this->listedPosts($api);

        // A post page Sneeze compiles (publish, the canvas preview, rebuildPages): the post fields
        // come from the page, and the body is the page's block tree, Pro mode blocks included.
        if ($isPostPage && $this->previewPost === null) {
            $post = (new CmsStore($api))->pages()->find((int) $source['id']);
            if ($post !== null) {
                $post['title'] = (string) ($source['title'] ?? $post['title']);
                $value['post'] = $this->templatePost($api, $post, $listed, $options);
                try {
                    $value['post']['body'] = $api->renderBlocks(is_array($source['blocks'] ?? null) ? $source['blocks'] : [], [
                        'id' => (int) $source['id'],
                        'slug' => (string) ($source['slug'] ?? ''),
                        'title' => $post['title'],
                        'lang' => (string) ($source['lang'] ?? ''),
                    ]);
                } catch (Throwable) {
                    // Keep the stored body.
                }
                $decorated = $this->decorateBody($api, (string) $value['post']['body'], $options, $post);
                $value['post']['body'] = $decorated['html'];
                $value['post']['toc'] = $decorated['toc'];
                $value['post']['has_toc'] = $decorated['toc'] !== [];
                $head = $this->postPage($api, $post);
                unset($head['title'], $head['slug']);
                $value['page'] = array_merge($page, $head);
                return $value;
            }
        }

        $term = null;
        if (preg_match('#^posts/(tag|category|author)/([^/]+)$#', $slug, $m)) {
            foreach (CmsPublish::terms($listed, $m[1]) as $name) {
                if (CmsPublish::termSlug($name) === $m[2]) {
                    $term = ['kind' => $m[1], 'name' => $name];
                    break;
                }
            }
            if ($term === null) {
                return $value;
            }
        }
        if ($slug === 'posts' || $term !== null) {
            $posts = CmsPublish::pinnedFirst($term === null ? $listed : CmsPublish::withTerm($listed, $term['kind'], $term['name']));
            $items = [];
            foreach ($posts as $post) {
                $items[] = $this->itemFor($api, $post, $options);
            }
            $value['posts'] = $items;
            // The preview shows the list as rendered; the live JSON would replace it.
            $json = $preview ? '' : $api->publicPath(CmsPublish::JSON_PATH);
            $heading = $term === null ? (string) $options['list_heading'] : $this->termHeading($api, $term['kind'], $term['name']);
            $value['listing'] = [
                'kind' => $term['kind'] ?? 'all',
                'is_all' => $term === null,
                'is_term' => $term !== null,
                'name' => $term['name'] ?? '',
                'heading' => $heading,
                'tag' => ($term['kind'] ?? '') === 'tag' ? $term['name'] : '',
                'author' => ($term['kind'] ?? '') === 'author' ? $term['name'] : '',
                'category' => ($term['kind'] ?? '') === 'category' ? $term['name'] : '',
                'json' => $json,
                'feed' => $api->publicPath($term === null ? 'feed.xml' : CmsPublish::termFeedPath($term['kind'], $term['name'])),
            ];
            // Templates written before tag pages existed read these two.
            $value['cms']['list_heading'] = $heading;
            $value['posts_json'] = $term === null ? $json : '';
            return $value;
        }

        $name = substr($slug, strlen('posts/'));
        $live = $this->previewPosts ?? $this->publishedPosts((new CmsStore($api))->posts());
        if ($this->previewPost !== null && CmsPublish::postFile($this->previewPost) === $name) {
            $live = [$this->previewPost];
        }
        foreach ($live as $post) {
            if (CmsPublish::postFile($post) !== $name) {
                continue;
            }
            $value['post'] = $this->templatePost($api, $post, $listed, $options);
            break;
        }
        return $value;
    }

    /**
     * Template fields for one post, with linked tags, the older and newer post, and related posts.
     *
     * @param array<string, mixed> $post
     * @param list<array<string, mixed>> $listed every listed post, newest first
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function templatePost(PluginApi $api, array $post, array $listed, array $options): array
    {
        $post['translations'] = $this->translationsOf($api, $post, $listed);
        $out = CmsPublish::templatePost($post, $api->publicPath(CmsPublish::postPath($post)), $options, $this->termHref($api, $options));
        $decorated = $this->decorateBody($api, (string) $out['body'], $options, $post);
        $out['body'] = $decorated['html'];
        $out['toc'] = $decorated['toc'];
        $out['has_toc'] = $decorated['toc'] !== [];
        // Alt text and size from the media library. Sneeze adds the focal point and crops itself
        // when it compiles the page.
        $media = $this->mediaFor($api, (string) $out['image']);
        $out['image_alt'] = trim((string) ($media['alt'] ?? ''));
        $out['image_width'] = (int) ($media['width'] ?? 0) ?: '';
        $out['image_height'] = (int) ($media['height'] ?? 0) ?: '';
        $link = function (?array $other) use ($api, $options): ?array {
            if ($other === null) {
                return null;
            }
            return $this->itemFor($api, $other, $options);
        };
        $neighbours = CmsPublish::neighbours($listed, $post);
        $out['older'] = $link($neighbours['older']);
        $out['newer'] = $link($neighbours['newer']);
        $out['has_nav'] = $out['older'] !== null || $out['newer'] !== null;
        $out['related'] = array_map($link, CmsPublish::related($listed, $post, 3));
        $out['series'] = null;
        $series = CmsPublish::series($listed, $post);
        if ($series !== null) {
            $parts = [];
            foreach ($series['parts'] as $i => $part) {
                $item = $this->itemFor($api, $part, $options);
                $item['part'] = $i + 1;
                $item['is_current'] = $i + 1 === $series['part'];
                $parts[] = $item;
            }
            $out['series'] = [
                'name' => $series['name'],
                'part' => $series['part'],
                'total' => $series['total'],
                'label' => CmsDesign::seriesLabel((string) $options['series_label'], $series['part'], $series['total'], $series['name']),
                'parts' => $parts,
                'previous' => $link($series['previous']),
                'next' => $link($series['next']),
                'has_nav' => $series['previous'] !== null || $series['next'] !== null,
            ];
        }
        $out['has_series'] = $out['series'] !== null;
        return $out;
    }

    private function termHeading(PluginApi $api, string $kind, string $name): string
    {
        $options = $this->design($api);
        return CmsDesign::termHeading((string) $options[$kind . '_heading'], $name);
    }

    /** @return array<string, mixed> */
    private function termPage(PluginApi $api, string $kind, string $name): array
    {
        $heading = $this->termHeading($api, $kind, $name);
        $url = $api->publicPath(CmsPublish::termPath($kind, $name));
        $site = $api->site();
        return [
            'title' => $heading,
            'slug' => 'posts/' . $kind . '/' . CmsPublish::termSlug($name),
            'seo_title' => $heading,
            'seo_description' => $heading . ' · ' . (string) ($site['title'] ?? ''),
            'robots' => 'index,follow',
            'canonical' => $url,
            'og_image' => '',
            'json_ld' => CmsPublish::jsonLdText($api->jsonLd('CollectionPage', ['name' => $heading, 'url' => $url])),
        ];
    }

    /**
     * @param list<array<string, mixed>> $posts
     */
    private function feed(PluginApi $api, array $posts, string $title = '', string $self = 'feed.xml'): string
    {
        $site = $api->site();
        $items = [];
        foreach (array_values($posts) as $post) {
            $description = trim((string) ($post['seo_description'] ?? ''));
            if ($description === '') {
                $description = trim((string) ($post['excerpt'] ?? ''));
            }
            $items[] = [
                'title' => (string) ($post['title'] ?? ''),
                'link' => $api->publicPath(CmsPublish::postPath($post)),
                'description' => $description,
                'published_at' => (string) ($post['published_at'] ?? $post['updated_at'] ?? ''),
            ];
        }
        $siteTitle = (string) ($site['title'] ?? '');
        $feedTitle = $title === '' ? $siteTitle : ($siteTitle === '' ? $title : $siteTitle . ' · ' . $title);
        // Sneeze renders the XML and runs feed.entries, so other plugins can add to it.
        $entries = [];
        foreach (array_values($posts) as $i => $post) {
            $entry = [
                'title' => $items[$i]['title'],
                'url' => $items[$i]['link'],
                'date' => $items[$i]['published_at'],
                'summary' => $items[$i]['description'],
                'author' => trim((string) ($post['author_name'] ?? '')),
            ];
            if (($post['source'] ?? '') === 'page') {
                // A page keeps its feed id when it is renamed.
                $entry['id'] = $api->publicPath(CmsPublish::INDEX_PATH) . '#page-' . (int) $post['page_id'];
            }
            $entries[] = $entry;
        }
        return $api->renderFeed([
            'title' => $feedTitle,
            'link' => $api->publicPath($title === '' ? CmsPublish::INDEX_PATH : (string) preg_replace('/\.xml$/', '.html', $self)),
            'url' => $api->publicPath($self),
            'description' => 'Posts from ' . ($feedTitle !== '' ? $feedTitle : 'this site'),
            'format' => 'rss',
            'id' => $self === 'feed.xml' ? 'cms' : 'cms:' . $self,
            'entries' => $entries,
        ]);
    }

    /**
     * Sitemap entries for hand-made files in posts/ (everything else has a page row or is generated).
     *
     * @return list<array{loc: string, lastmod: string}>
     */
    private function postSitemapUrls(PluginApi $api): array
    {
        $listed = $this->listedPosts($api);
        // posts.html and the term pages are generatedPages(); CMS posts are pages. Only hand-made files are left.
        $urls = [];
        foreach ($listed as $post) {
            // CMS posts are pages, so core's sitemap has them already.
            if (($post['source'] ?? 'cms') !== 'file') {
                continue;
            }
            $urls[] = [
                'loc' => $api->publicPath(CmsPublish::postPath($post)),
                'lastmod' => $this->lastmod($post['updated_at'] ?? $post['published_at'] ?? ''),
            ];
        }
        return $urls;
    }

    /** @param array<string, mixed> $post */
    private function postPage(PluginApi $api, array $post): array
    {
        $canonical = trim((string) ($post['canonical_url'] ?? ''));
        $shared = trim((string) ($post['share_token'] ?? '')) !== '';
        if ($canonical === '') {
            $canonical = $shared ? $api->publicPath((string) $post['page_slug'] . '.html') : $api->publicPath(CmsPublish::postPath($post));
        }
        $og = trim((string) ($post['og_image'] ?? ''));
        if ($og === '') {
            $og = trim((string) ($post['featured_image'] ?? ''));
        }
        $ogAbs = $og !== '' ? $api->publicPath($og) : '';
        $seoTitle = trim((string) ($post['seo_title'] ?? '')) ?: (string) ($post['title'] ?? '');
        $seoDescription = trim((string) ($post['seo_description'] ?? '')) ?: trim((string) ($post['excerpt'] ?? ''));
        return [
            'title' => (string) ($post['title'] ?? ''),
            'slug' => 'posts/' . CmsPublish::postFile($post),
            'seo_title' => $seoTitle,
            'seo_description' => $seoDescription,
            'robots' => $shared || !empty($post['private']) ? 'noindex,nofollow' : (trim((string) ($post['robots'] ?? '')) ?: 'index,follow'),
            'canonical' => $canonical,
            'og_image' => $ogAbs,
            'json_ld' => CmsPublish::jsonLdText($api->jsonLd('BlogPosting', CmsPublish::postJsonLdData($post, $canonical, $ogAbs, (string) $api->site()['title'])), $post),
        ];
    }

    /** @return array<string, mixed> */
    private function indexPage(PluginApi $api): array
    {
        $site = $api->site();
        $url = $api->publicPath(CmsPublish::INDEX_PATH);
        return [
            'title' => 'Posts',
            'slug' => 'posts',
            'seo_title' => 'Posts',
            'seo_description' => 'Posts from ' . (string) ($site['title'] ?? ''),
            'robots' => 'index,follow',
            'canonical' => $url,
            'og_image' => '',
            'json_ld' => CmsPublish::jsonLdText($api->jsonLd('CollectionPage', ['name' => 'Posts', 'url' => $url])),
        ];
    }

    private const TEMPLATE_NAMES = ['post' => 'Post', 'posts' => 'Posts'];

    /**
     * Create the Post and Posts templates when they are missing, and move a template that
     * still equals an earlier default to the current one. Edited templates are left alone.
     */
    private function ensureTemplate(PluginApi $api): void
    {
        foreach (self::TEMPLATE_NAMES as $kind => $label) {
            $existing = $this->templateBySlug($api, $kind);
            $outdated = $existing !== null && (
                CmsDesign::isPreviousDefault($kind, $existing)
                || ($kind === 'post' && CmsPublish::isLegacyPostShell((string) ($existing['html'] ?? '')))
            );
            if ($existing !== null && !$outdated) {
                continue;
            }
            $this->saveKindTemplate($api, $kind, CmsDesign::defaultTemplate($kind), $existing);
        }
    }

    /**
     * @param array{html: string, css: string, js: string} $code
     * @param array<string, mixed>|null $existing
     * @return array<string, mixed>
     */
    private function saveKindTemplate(PluginApi $api, string $kind, array $code, ?array $existing): array
    {
        $data = [
            'name' => self::TEMPLATE_NAMES[$kind],
            'slug' => $kind,
            'html' => $code['html'],
            'css' => $code['css'],
            'js' => $code['js'],
        ];
        if ($existing !== null) {
            $data['id'] = (int) $existing['id'];
            $name = trim((string) ($existing['name'] ?? ''));
            if ($name !== '') {
                $data['name'] = $name;
            }
        }
        return $api->saveTemplate($data);
    }

    /**
     * Everything the Design tab shows: options, both templates, the field reference, and
     * the posts it can preview with.
     *
     * @return array<string, mixed>
     */
    private function designState(PluginApi $api): array
    {
        $this->ensureTemplate($api);
        $templates = [];
        foreach (CmsDesign::KINDS as $kind) {
            $row = $this->templateBySlug($api, $kind) ?? [];
            $html = (string) ($row['html'] ?? '');
            $templates[$kind] = [
                'id' => (int) ($row['id'] ?? 0),
                'name' => (string) ($row['name'] ?? self::TEMPLATE_NAMES[$kind]),
                'html' => $html,
                'css' => (string) ($row['css'] ?? ''),
                'js' => (string) ($row['js'] ?? ''),
                'is_default' => CmsDesign::isDefault($kind, $row),
                'uses_options' => CmsDesign::usesOptions($html),
                'fields' => CmsDesign::fields($kind),
            ];
        }
        $posts = [];
        foreach ($this->publishedPosts((new CmsStore($api))->posts()) as $post) {
            $posts[] = ['id' => (int) $post['id'], 'title' => (string) ($post['title'] ?? '')];
        }
        return [
            'options' => CmsDesign::clean($api->option('design', [])),
            'schema' => CmsDesign::schema(),
            'templates' => $templates,
            'posts' => $posts,
            'posts_page' => ($host = $this->postsPage($api)) === null ? null : ['id' => (int) $host['id'], 'status' => (string) ($host['status'] ?? '')],
        ];
    }

    /**
     * Preview one post page or posts.html from unsaved template code and options.
     *
     * @param array<string, mixed> $body
     */
    private function designPreview(PluginApi $api, array $body): string
    {
        $kind = in_array($body['kind'] ?? '', CmsDesign::KINDS, true) ? (string) $body['kind'] : 'post';
        $code = [
            'html' => (string) ($body['html'] ?? ''),
            'css' => (string) ($body['css'] ?? ''),
            'js' => (string) ($body['js'] ?? ''),
        ];
        if (trim($code['html']) === '') {
            $code = CmsDesign::defaultTemplate($kind);
        }
        $posts = $kind === 'posts' ? $this->listedPosts($api) : $this->publishedPosts((new CmsStore($api))->posts());
        if ($posts === []) {
            $sample = CmsDesign::samplePost();
            $second = $sample;
            $second['id'] = -1;
            $second['title'] = 'Another sample post';
            $second['file'] = 'another-sample-post';
            $posts = [$sample, $second];
        }
        $post = $this->findById($posts, (int) ($body['post_id'] ?? 0)) ?? $posts[0];

        $this->previewDesign = CmsDesign::clean($body['options'] ?? $api->option('design', []));
        $this->previewPosts = $posts;
        try {
            $spec = [
                'template' => $code,
                'preview' => true,
            ];
            if ($kind === 'post') {
                $spec['page'] = $this->postPage($api, $post);
                $spec['content'] = CmsPublish::usesContentSlot($code['html']) ? CmsPublish::article($post) : '';
            } else {
                $spec['page'] = $this->indexPage($api);
                $spec['content'] = CmsPublish::usesContentSlot($code['html']) ? CmsPublish::indexSection($this->withHrefs($api, $posts)) : '';
            }
            return $api->compileDocument($spec);
        } finally {
            $this->previewDesign = null;
            $this->previewPosts = null;
        }
    }

    /**
     * One post, saved or not, in the real Post template with the saved layout options.
     *
     * @param array<string, mixed> $post
     */
    private function postPreview(PluginApi $api, array $post): string
    {
        $template = $this->templateBySlug($api, 'post');
        $code = is_array($template) && trim((string) ($template['html'] ?? '')) !== '' ? [
            'html' => (string) $template['html'],
            'css' => (string) ($template['css'] ?? ''),
            'js' => (string) ($template['js'] ?? ''),
        ] : CmsDesign::defaultTemplate('post');
        $this->previewDesign = CmsDesign::clean($api->option('design', []));
        $this->previewPost = $post;
        try {
            return $api->compileDocument([
                'template' => $code,
                'preview' => true,
                'page' => $this->postPage($api, $post),
                'content' => CmsPublish::usesContentSlot($code['html']) ? CmsPublish::article($post) : '',
            ]);
        } finally {
            $this->previewDesign = null;
            $this->previewPost = null;
        }
    }

    /**
     * Body HTML for the post editor: library images (stored by their
     * public uploads/ path) point at the studio so they show before anything is published.
     */
    private function studioImages(PluginApi $api, string $html): string
    {
        if (!str_contains($html, '<img')) {
            return $html;
        }
        $compiled = $api->compileDocument([
            'template' => ['html' => '<!DOCTYPE html><html><head><title>preview</title></head><body><div data-cms-md>{{slot:content}}<div data-cms-md-end></div></div></body></html>'],
            'page' => ['title' => 'preview', 'slug' => 'cms-markdown', 'header_mode' => 'none', 'footer_mode' => 'none'],
            'content' => $html,
            'preview' => true,
        ]);
        if (!preg_match('#<div data-cms-md>(.*)<div data-cms-md-end></div>#s', $compiled, $m)) {
            return $html;
        }
        return $m[1];
    }

    /** @return array<string, mixed>|null */
    private function templateBySlug(PluginApi $api, string $slug): ?array
    {
        foreach ($api->templates() as $tpl) {
            if (($tpl['slug'] ?? '') === $slug) {
                return $tpl;
            }
        }
        return null;
    }

    /**
     * Ship the CMS block types in code (API 7). Types saved by earlier versions are adopted in
     * place first, so pages that use them keep their blocks. Sneeze fills each one from the render
     * callback at publish time; the dynamic ones get their post data there.
     */
    private function registerBlockTypes(PluginApi $api): void
    {
        $defs = $this->blockTypeDefs();
        if ($api->option('block_types_api7') !== true) {
            try {
                CmsBlockTypes::adopt($defs);
                $api->setOption('block_types_api7', true);
            } catch (Throwable $e) {
                $api->log('error', 'Block types from an earlier version were not adopted: ' . $e->getMessage());
            }
        }
        foreach ($defs as $def) {
            $kind = CmsBlocks::kind((string) $def['slug']);
            $api->registerBlockType(CmsBlockTypes::spec($def, $kind === null ? null : function (array $data, array $context) use ($api, $kind): array {
                return $this->dynamicBlockData($api, $kind, $data, is_array($context['page'] ?? null) ? $context['page'] : []);
            }));
        }
    }

    /** @return list<array<string, mixed>> */
    private function blockTypeDefs(): array
    {
        return [CmsPosts::bodyBlockType(), ...$this->listBlockTypeDefs(), ...CmsBlocks::definitions()];
    }

    /** @return list<array<string, mixed>> */
    private function listBlockTypeDefs(): array
    {
        return [
            [
                'name' => 'CMS entry',
                'slug' => 'cms_entry',
                'category' => 'cms',
                'icon' => '◎',
                'schema' => [
                    'fields' => [
                        ['name' => 'title', 'label' => 'Title', 'type' => 'text'],
                        ['name' => 'excerpt', 'label' => 'Excerpt', 'type' => 'textarea'],
                        ['name' => 'body', 'label' => 'Body HTML', 'type' => 'richtext'],
                        ['name' => 'image', 'label' => 'Image', 'type' => 'image'],
                        ['name' => 'url', 'label' => 'URL', 'type' => 'url'],
                        ['name' => 'author_name', 'label' => 'Author', 'type' => 'text'],
                    ],
                    'slots' => [],
                ],
                'html' => <<<'HTML'
<article class="cms-entry wrap">
  {{#if image}}<div class="cms-entry__media"><img src="{{image}}" alt="" loading="lazy" decoding="async"></div>{{/if}}
  <h2>{{title}}</h2>
  {{#if author_name}}<p class="cms-entry__meta">{{author_name}}</p>{{/if}}
  {{#if excerpt}}<p class="lede">{{excerpt}}</p>{{/if}}
  <div class="prose">{{{body}}}</div>
  {{#if url}}<p><a class="btn" href="{{url}}">Read more</a></p>{{/if}}
</article>
HTML,
                'css' => <<<'CSS'
.cms-entry { padding: 2rem 0; }
.cms-entry__media { margin-bottom: 1rem; }
.cms-entry__media img { border-radius: var(--radius-md); width: 100%; }
.cms-entry__meta { color: var(--color-muted); font-size: .9rem; }
CSS,
                'js' => '',
            ],
            [
                'name' => 'CMS list',
                'slug' => 'cms_list',
                'category' => 'cms',
                'icon' => '☰',
                'schema' => [
                    'fields' => [
                        ['name' => 'heading', 'label' => 'Heading', 'type' => 'text'],
                        ['name' => 'limit', 'label' => 'Limit', 'type' => 'number'],
                        ['name' => 'tag', 'label' => 'Filter tag', 'type' => 'text'],
                        ['name' => 'category', 'label' => 'Filter category', 'type' => 'text'],
                    ],
                    'slots' => [],
                ],
                'html' => <<<'HTML'
<section class="cms-list wrap">
  {{#if heading}}<h2>{{heading}}</h2>{{/if}}
  <div class="cms-list__items">
    {{#each items}}
    <article class="cms-list__item">
      {{#if image}}<a href="{{url}}"><img src="{{image}}" alt="" loading="lazy" decoding="async"></a>{{/if}}
      <h3><a href="{{url}}">{{title}}</a></h3>
      {{#if excerpt}}<p>{{excerpt}}</p>{{/if}}
    </article>
    {{/each}}
  </div>
</section>
HTML,
                'css' => <<<'CSS'
.cms-list { padding: 2rem 0; }
.cms-list__items { display: grid; gap: 1.25rem; }
.cms-list__item { padding: 1rem 0; border-bottom: 1px solid var(--color-border); }
.cms-list__item img { border-radius: var(--radius-md); margin-bottom: .75rem; max-height: 12rem; width: 100%; object-fit: cover; }
.cms-list__item h3 { margin: 0 0 .35rem; }
.cms-list__item p { margin: 0; color: var(--color-muted); }
CSS,
                'js' => '',
            ],
        ];
    }

    /** The CMS box in the page settings, filled by the studio script for the open page. */
    private function pagePanelHtml(): string
    {
        return <<<'HTML'
<div id="cms-page-panel" class="cms-page-panel">
  <p data-cms-page-state class="muted">Tick <strong>List on posts.html</strong> above to show this page with the posts.</p>
  <p data-cms-page-blocks class="muted" hidden>This page shows posts (Latest posts, Tag list, Post archive, or CMS list). Publishing posts republishes it.</p>
  <p data-cms-page-owner class="muted" hidden>This page publishes posts.html itself, so the CMS leaves that file alone.</p>
  <p><a data-cms-page-list href="#" target="_blank" rel="noopener">Open posts.html</a></p>
</div>
HTML;
    }

    private function workspaceHtml(): string
    {
        return <<<'HTML'
<div id="cms-workspace">
  <div class="cms-brand" role="img" aria-label="Tissue"></div>
  <div class="cms-tabs" id="cms-tabs" role="tablist" aria-label="Studio sections">
    <button type="button" class="is-active" data-cms-tab="posts">Posts</button>
    <button type="button" data-cms-tab="design" data-cms-admin hidden>Post design</button>
    <button type="button" data-cms-tab="sources" data-cms-admin hidden>Remote sources</button>
  </div>
  <p id="cms-status" class="muted"></p>
  <section class="cms-panel is-active" id="cms-panel-posts">
    <div class="cms-list-view" id="cms-list-view">
      <div class="cms-posts-toolbar">
        <h3>Posts</h3>
        <button type="button" class="btn btn--primary btn--sm" id="cms-new-post">New post</button>
        <select id="cms-template-pick" aria-label="Start from a template" hidden></select>
        <button type="button" class="btn btn--ghost btn--sm" id="cms-toggle-calendar">Calendar</button>
        <button type="button" class="btn btn--ghost btn--sm" id="cms-toggle-io" aria-expanded="false" aria-controls="cms-io">Import and export</button>
        <button type="button" class="btn btn--ghost btn--sm" id="cms-toggle-comments" data-cms-admin hidden>Comments <span id="cms-comments-count"></span></button>
        <button type="button" class="btn btn--ghost btn--sm" id="cms-publish-posts">Publish posts</button>
      </div>
      <div class="cms-publish-result" id="cms-publish-result" role="status" hidden></div>
      <p class="muted">Publishing writes posts/{title-date}.html for each post, posts.html, posts/index.json, feed.xml, a page and feed for each tag and category, and sitemap.xml. <span data-cms-admin hidden>Change how these pages look under <a href="#" data-cms-goto="design">Post design</a>.</span></p>
      <div class="cms-list-filters">
        <div class="cms-seg cms-seg--small" id="cms-post-filter" role="tablist" aria-label="Show">
          <button type="button" class="is-active" data-filter="all">All <span data-count="all"></span></button>
          <button type="button" data-filter="published">Published <span data-count="published"></span></button>
          <button type="button" data-filter="scheduled">Scheduled <span data-count="scheduled"></span></button>
          <button type="button" data-filter="draft">Drafts <span data-count="draft"></span></button>
          <button type="button" data-filter="pinned">Pinned <span data-count="pinned"></span></button>
          <button type="button" data-filter="attention" title="Unsaved edits, or scheduled posts that are overdue">Needs attention <span data-count="attention"></span></button>
          <button type="button" data-filter="trash">Trash <span data-count="trash"></span></button>
        </div>
        <input type="search" id="cms-post-search" class="cms-list-search" placeholder="Search titles, tags, series" aria-label="Search posts">
        <select id="cms-filter-term" class="cms-list-filter" aria-label="Category, tag or series"><option value="">Any category, tag or series</option></select>
        <label class="cms-list-date">From <input type="date" id="cms-filter-from"></label>
        <label class="cms-list-date">To <input type="date" id="cms-filter-to"></label>
        <button type="button" class="btn btn--ghost btn--sm" id="cms-filter-reset" hidden>Clear filters</button>
      </div>
      <div class="cms-bulk" id="cms-bulk" hidden>
        <strong id="cms-bulk-count"></strong>
        <select id="cms-bulk-action" aria-label="Action for the selected posts"></select>
        <input type="text" id="cms-bulk-value" list="cms-term-list" placeholder="Name" aria-label="Tag, category or series" hidden>
        <button type="button" class="btn btn--primary btn--sm" id="cms-bulk-apply">Apply</button>
        <button type="button" class="btn btn--ghost btn--sm" id="cms-bulk-clear">Clear selection</button>
      </div>
      <p class="cms-trash-note" id="cms-trash-note" hidden><span>Posts in the trash are off the site and are deleted for good after 30 days. Restoring one brings it back as a draft.</span> <button type="button" class="btn btn--ghost btn--sm" id="cms-empty-trash">Empty trash</button></p>
      <div class="cms-comments-panel" id="cms-comments-panel" hidden>
        <h4>Comments waiting for approval</h4>
        <ul class="cms-comments-list" id="cms-comments-list"></ul>
      </div>
      <div class="cms-io" id="cms-io" hidden>
        <div class="cms-io__row">
          <select id="cms-import-format" aria-label="Import from"><option value="wxr">WordPress export (.xml)</option><option value="markdown">Markdown files (.md)</option><option value="json">JSON from this plugin</option></select>
          <input type="file" id="cms-import-file" multiple aria-label="Files to import">
          <button type="button" class="btn btn--primary btn--sm" id="cms-import-run">Import</button>
        </div>
        <p class="muted">Posts keep their dates. Published ones go live, and their old addresses redirect to the new ones.</p>
        <div class="cms-io__row">
          <button type="button" class="btn btn--ghost btn--sm" id="cms-export-json">Export JSON</button>
          <button type="button" class="btn btn--ghost btn--sm" id="cms-export-markdown">Export Markdown (zip)</button>
        </div>
      <details class="cms-orphans" id="cms-orphans">
        <summary>Find orphan posts</summary>
        <p class="muted">Looks in <code>posts/</code> for files that are not posts here, and for posts whose file is missing.</p>
        <div class="cms-io__row"><button type="button" class="btn btn--primary btn--sm" data-orphans-scan>Scan posts/</button></div>
        <div data-orphans-list></div>
      </details>
      </div>
      <div class="cms-calendar" id="cms-calendar" hidden>
        <div class="cms-calendar__bar">
          <button type="button" class="btn btn--ghost btn--sm" id="cms-calendar-prev" aria-label="Previous month">←</button>
          <strong id="cms-calendar-title"></strong>
          <button type="button" class="btn btn--ghost btn--sm" id="cms-calendar-next" aria-label="Next month">→</button>
          <button type="button" class="btn btn--ghost btn--sm" id="cms-calendar-today">Today</button>
          <span class="cms-cal-legend" aria-hidden="true"><i class="cms-cal-dot"></i>Draft <i class="cms-cal-dot is-scheduled"></i>Scheduled <i class="cms-cal-dot is-published"></i>Published</span>
          <span class="muted">Click an empty day to start a draft there. Drag a draft or scheduled post to another day, or focus it and press Shift with the arrow keys.</span>
        </div>
        <div class="cms-cal" id="cms-calendar-grid"></div>
      </div>
      <div class="cms-table-wrap">
        <table class="cms-table" id="cms-post-table">
          <thead><tr>
            <th class="cms-table__check"><input type="checkbox" id="cms-select-all" aria-label="Select all"></th>
            <th aria-sort="none"><button type="button" class="cms-sort" data-sort="title">Title</button></th><th aria-sort="none"><button type="button" class="cms-sort" data-sort="status">Status</button></th><th class="cms-table__hide-sm">Categories and tags</th><th aria-sort="none"><button type="button" class="cms-sort" data-sort="date">Date</button></th>
          </tr></thead>
          <tbody id="cms-post-list"></tbody>
        </table>
      </div>
      <p class="muted cms-post-empty" id="cms-post-empty" hidden>No posts here.</p>
      <datalist id="cms-term-list"></datalist>
      <datalist id="cms-series-list"></datalist>
      <div class="cms-found" id="cms-found" hidden>
        <h4>Other files in posts/</h4>
        <p class="muted">HTML files someone put in posts/ by hand. posts.html lists them too, using each file’s title, description, first image, and date. Publish posts to refresh the list after adding or removing one.</p>
        <ul class="cms-found__list" id="cms-found-list"></ul>
      </div>
    </div>

    <form id="cms-post-form" class="cms-editor" novalidate hidden>
      <input type="hidden" id="cms-post-id">
      <header class="cms-editor__bar">
        <button type="button" class="btn btn--ghost btn--sm" id="cms-editor-back">← All posts</button>
        <span class="cms-pill" id="cms-editor-state">Draft</span>
        <button type="button" class="cms-pill cms-pill--check" id="cms-check-badge" title="Open the writing checks" hidden></button>
        <span class="muted cms-editor__saved" id="cms-editor-saved" aria-live="polite"></span>
        <span class="cms-editor__spacer"></span>
        <button type="button" class="btn btn--ghost btn--sm" id="cms-toggle-side" aria-pressed="false" aria-controls="cms-editor-side" title="Show or hide the post settings: date, categories, image, SEO">Settings</button>
        <button type="button" class="btn btn--ghost btn--sm" id="cms-focus-post" title="Hide the studio around the editor (Esc leaves)">Focus</button>
        <button type="button" class="btn btn--ghost btn--sm" id="cms-split-post" aria-pressed="false" title="Show the post as it will look beside the text">Live preview</button>
        <button type="button" class="btn btn--ghost btn--sm" id="cms-preview-post">Preview</button>
        <button type="submit" class="btn btn--ghost btn--sm" id="cms-save-post" title="Save (Ctrl or Cmd + S)">Save</button>
        <button type="button" class="btn btn--primary btn--sm" id="cms-save-publish" title="Publish (Ctrl or Cmd + Enter)">Publish</button>
      </header>
      <div class="cms-editor__banner" id="cms-draft-banner" hidden>
        <span id="cms-draft-text"></span>
        <button type="button" class="btn btn--primary btn--sm" id="cms-draft-restore">Restore them</button>
        <button type="button" class="btn btn--ghost btn--sm" id="cms-draft-discard">Discard</button>
      </div>
      <div class="cms-editor__layout">
        <div class="cms-editor__main">
          <textarea id="cms-post-title" class="cms-editor__title" rows="1" placeholder="Title" aria-label="Title" spellcheck="true"></textarea>
          <p class="cms-editor__address muted" id="cms-post-address">
            <span data-addr-fixed hidden><a data-addr-link href="#" target="_blank" rel="noopener"></a> <small>The address stays the same after the post is published, even if the slug changes.</small></span>
            <span data-addr-new><span data-addr-prefix></span><input type="text" id="cms-address-slug" class="cms-editor__slug" aria-label="Slug (the post’s address)" placeholder="slug" size="22" autocomplete="off"><span data-addr-suffix></span> <small>The address is fixed when the post first goes live.</small></span>
          </p>
          <div class="cms-md-tools">
            <button type="button" class="btn btn--ghost btn--sm" id="cms-insert-image">Insert image</button>
            <button type="button" class="btn btn--ghost btn--sm" id="cms-upload-image">Upload image</button>
            <input type="file" id="cms-upload-image-file" accept="image/*" multiple hidden>
            <span class="muted">or drop or paste images into the text</span>
            <details class="cms-menu" id="cms-snippet-menu">
              <summary class="btn btn--ghost btn--sm">Snippets</summary>
              <div class="cms-menu__body">
                <select id="cms-snippet-pick" aria-label="Insert a snippet" hidden></select>
                <input type="text" id="cms-snippet-name" placeholder="Name for a new snippet" aria-label="Name for a new snippet or template">
                <button type="button" class="btn btn--ghost btn--sm" id="cms-snippet-save" title="Keep the selected text as a snippet">Save selection</button>
                <button type="button" class="btn btn--ghost btn--sm" id="cms-template-save" title="Keep the whole text as a template for new posts">Save as template</button>
              </div>
            </details>
          </div>
          <div class="quill-field cms-body-editor" id="cms-body-editor" hidden></div>
          <textarea id="cms-post-body" class="code-textarea" rows="24" spellcheck="false" placeholder="&lt;p&gt;Write the post here.&lt;/p&gt;" aria-label="Body"></textarea>
          <small class="muted" id="cms-post-body-note" hidden>The text editor is off in Settings, so the body is edited as HTML.</small>
          <p class="muted cms-editor__count" id="cms-word-count"></p>
        </div>
        <aside class="cms-editor__side" id="cms-editor-side" aria-label="Post settings">
          <details class="cms-side" open>
            <summary>Publishing</summary>
            <div class="contact-form__field"><label for="cms-post-status">Status</label>
              <select id="cms-post-status"><option value="draft">Draft</option><option value="published">Published</option></select>
            </div>
            <div class="contact-form__field"><label for="cms-post-published-at">Publish date</label><input type="datetime-local" id="cms-post-published-at">
              <span class="cms-presets" role="group" aria-label="Date shortcuts"><button type="button" class="btn btn--ghost btn--sm" data-preset="now">Now</button><button type="button" class="btn btn--ghost btn--sm" data-preset="tomorrow">Tomorrow 08:00</button><button type="button" class="btn btn--ghost btn--sm" data-preset="monday">Next Monday 08:00</button><button type="button" class="btn btn--ghost btn--sm" data-preset="clear">Clear</button></span>
              <small class="muted" id="cms-post-schedule-note">Leave empty to use the time you publish. Pick a future time to schedule the post.</small>
            </div>
            <label class="cms-check"><input type="checkbox" id="cms-post-pinned"> <span>Pin to the top<small class="muted">First on posts.html and in Latest posts blocks.</small></span></label>
            <div class="contact-form__field"><label for="cms-post-slug">Slug</label><input type="text" id="cms-post-slug" placeholder="made from the title"></div>
          </details>
          <details class="cms-side">
            <summary>Post type</summary>
            <div class="contact-form__field"><label for="cms-post-type">Type</label>
              <select id="cms-post-type"><option value="article">Article</option><option value="link">Link post (comments on an address)</option><option value="note">Note (short, no headline needed)</option></select>
            </div>
            <div class="contact-form__field"><label for="cms-post-link">Linked address</label><input type="url" id="cms-post-link" placeholder="https://"><small class="muted">For link posts. Templates read it as {{post.link}} and {{post.is_link}}.</small></div>
          </details>
          <details class="cms-side" open>
            <summary>Categories, tags and series</summary>
            <div class="contact-form__field"><label for="cms-post-categories">Categories</label><input type="text" id="cms-post-categories" placeholder="news, product" list="cms-term-list"><small class="muted">Separate with commas.</small></div>
            <div class="contact-form__field"><label for="cms-post-tags">Tags</label><input type="text" id="cms-post-tags" placeholder="launch, seo"><small class="muted cms-suggest" id="cms-tag-suggest" hidden></small></div>
            <div class="contact-form__field"><label for="cms-post-series">Series</label><input type="text" id="cms-post-series" list="cms-series-list" placeholder="None">
              <small class="muted" id="cms-series-note">Posts with the same series name get “Part 1 of 3” and links between the parts, oldest first.</small>
            </div>
          </details>
          <details class="cms-side">
            <summary>Featured image</summary>
            <figure class="cms-featured" id="cms-featured-figure" hidden><img id="cms-featured-preview" alt=""></figure>
            <div class="cms-image-field"><button type="button" class="btn btn--ghost btn--sm" id="cms-pick-featured">Library</button><button type="button" class="btn btn--ghost btn--sm" id="cms-upload-featured">Upload</button><button type="button" class="btn btn--ghost btn--sm" id="cms-clear-featured" hidden>Remove</button><input type="file" id="cms-upload-featured-file" accept="image/*" hidden></div>
            <div class="contact-form__field"><label for="cms-post-featured" class="muted">Path</label><input type="text" id="cms-post-featured" placeholder="uploads/…"></div>
          </details>
          <details class="cms-side">
            <summary>Excerpt</summary>
            <div class="contact-form__field"><label for="cms-post-excerpt" class="sr-only">Excerpt</label><textarea id="cms-post-excerpt" rows="4"></textarea><small class="muted">Filled in from the text when empty. Type to override. Used in post lists and as the meta description.</small></div>
          </details>
          <details class="cms-side">
            <summary>Author</summary>
            <div class="contact-form__field"><label for="cms-post-author-name">Name</label><input type="text" id="cms-post-author-name" placeholder="Your name when left empty"></div>
            <div class="contact-form__field"><label for="cms-post-author-url">Link</label><input type="url" id="cms-post-author-url" placeholder="https://"></div>
          </details>
          <details class="cms-side">
            <summary>SEO and social</summary>
            <div class="cms-snippet" id="cms-snippet" aria-label="How the post may look in search results">
              <span class="cms-snippet__url" id="cms-snippet-url"></span>
              <span class="cms-snippet__title" id="cms-snippet-title"></span>
              <span class="cms-snippet__desc" id="cms-snippet-desc"></span>
            </div>
            <div class="contact-form__field"><label for="cms-post-seo-title">SEO title <span class="muted" data-cms-count="cms-post-seo-title" data-max="60"></span></label><input type="text" id="cms-post-seo-title" placeholder="Defaults to the title"></div>
            <div class="contact-form__field"><label for="cms-post-seo-description">Meta description <span class="muted" data-cms-count="cms-post-seo-description" data-max="160"></span></label><textarea id="cms-post-seo-description" rows="3" placeholder="Defaults to the excerpt"></textarea></div>
            <details class="cms-subside"><summary>More search and social options</summary>
            <div class="contact-form__field"><label for="cms-post-og-image">Social image</label>
              <div class="cms-image-field"><input type="text" id="cms-post-og-image" placeholder="Defaults to the featured image"><button type="button" class="btn btn--ghost btn--sm" id="cms-pick-og">Library</button></div>
            </div>
            <div class="contact-form__field"><label for="cms-post-canonical">Canonical URL</label><input type="url" id="cms-post-canonical" placeholder="The post’s own address"></div>
            <div class="contact-form__field"><label for="cms-post-robots">Search engines</label>
              <select id="cms-post-robots">
                <option value="index,follow">Show in search (index, follow)</option>
                <option value="noindex,follow">Hide from search (noindex, follow)</option>
                <option value="noindex,nofollow">Hide, don’t follow links (noindex, nofollow)</option>
              </select>
            </div>
            </details>
          </details>
          <details class="cms-side">
            <summary>Authors, language and visibility</summary>
            <div class="contact-form__field"><label for="cms-post-coauthors">Co-authors</label><input type="text" id="cms-post-coauthors" placeholder="Name, Name"><small class="muted">Listed after the author. Each gets an author page when author pages are on in Post design.</small></div>
            <div class="contact-form__field" id="cms-lang-field" hidden><label for="cms-post-lang">Language</label><select id="cms-post-lang"></select></div>
            <div class="contact-form__field" id="cms-translation-field" hidden><label for="cms-post-translation">Translation of</label><select id="cms-post-translation"></select><small class="muted">Links this post to the same text in another language.</small></div>
            <div class="contact-form__field"><label for="cms-post-priority">Sitemap priority</label><input type="number" id="cms-post-priority" min="0" max="1" step="0.1" placeholder="Default"><small class="muted">0 to 1. Leave empty for the default.</small></div>
            <div class="contact-form__field"><label for="cms-post-password">Password</label><input type="text" id="cms-post-password" autocomplete="off" placeholder="None"><small class="muted" title="The text is encrypted on the page and opens with the password in the visitor’s browser (https only). The post stays out of search, the feed and the sitemap. Anyone who can edit posts can read the password.">Encrypts the post. It stays out of search, the feed and the sitemap. Hover for details.</small></div>
            <div class="contact-form__field" id="cms-share-field"><label>Draft link</label>
              <p class="cms-side__actions"><button type="button" class="btn btn--ghost btn--sm" id="cms-share-toggle">Share a link</button></p>
              <small class="muted" id="cms-share-note">Publishes the draft at an address nobody can guess, hidden from search and the lists, until you turn it off.</small>
              <input type="text" id="cms-share-url" readonly hidden aria-label="Draft link">
            </div>
          </details>
          <details class="cms-side" id="cms-podcast-box" hidden>
            <summary>Podcast episode</summary>
            <div class="contact-form__field"><label for="cms-post-audio">Audio file</label><input type="text" id="cms-post-audio" placeholder="uploads/episode.mp3"><small class="muted">Upload the file in the media library and paste its path. Posts with audio join the podcast feed when it is on in Post design.</small></div>
            <div class="contact-form__field"><label for="cms-post-duration">Length</label><input type="text" id="cms-post-duration" placeholder="42 or 1:05:30"></div>
            <div class="contact-form__field"><label for="cms-post-episode">Episode number</label><input type="number" id="cms-post-episode" min="0"></div>
          </details>
          <details class="cms-side">
            <summary>Share and announce</summary>
            <p class="cms-side__actions"><button type="button" class="btn btn--ghost btn--sm" id="cms-make-og">Make a social image</button></p>
            <p class="cms-side__actions"><button type="button" class="btn btn--ghost btn--sm" id="cms-announce-mastodon">Post to Mastodon</button><button type="button" class="btn btn--ghost btn--sm" id="cms-announce-bluesky">Post to Bluesky</button><button type="button" class="btn btn--ghost btn--sm" id="cms-newsletter-draft">Email draft at Buttondown</button></p>
            <small class="muted" id="cms-outside-note">Works on published posts, once the accounts are set under Plugins, CMS settings. Nothing is posted until you press a button.</small>
          </details>
          <details class="cms-side" id="cms-helpers-box">
            <summary>Writing helpers</summary>
            <p class="cms-side__actions"><button type="button" class="btn btn--ghost btn--sm" id="cms-run-check">Check the post</button><button type="button" class="btn btn--ghost btn--sm" id="cms-check-links">Also check links</button></p>
            <div class="cms-check-out muted" id="cms-check-out" aria-live="polite">Word count, readability, an SEO checklist and missing alt text.</div>
          </details>
          <details class="cms-side" id="cms-revisions-box">
            <summary>History, comments and review</summary>
            <p class="muted cms-side__help">Every save is kept in the page history. Restoring a version there brings back its title, text and SEO fields.</p>
            <p class="cms-side__actions"><button type="button" class="btn btn--ghost btn--sm" id="cms-open-history">Version history</button><button type="button" class="btn btn--ghost btn--sm" id="cms-open-comments">Comments</button><button type="button" class="btn btn--ghost btn--sm" id="cms-open-review">Review</button></p>
          </details>
          <p class="cms-side__danger"><button type="button" class="btn btn--ghost btn--sm" id="cms-duplicate-post">Duplicate</button> <button type="button" class="btn btn--ghost btn--sm" id="cms-delete-post">Move to trash</button></p>
        </aside>
        <aside class="cms-editor__split" id="cms-split" aria-label="Live preview" hidden>
          <div class="cms-split__bar"><strong>Preview</strong>
            <span class="cms-seg cms-seg--small" data-cms-devices role="group" aria-label="Preview width"><button type="button" class="is-active" data-device="desktop">Desktop</button><button type="button" data-device="tablet">Tablet</button><button type="button" data-device="mobile">Mobile</button></span>
          </div>
          <iframe id="cms-split-frame" title="Live preview" sandbox="allow-same-origin allow-scripts"></iframe>
        </aside>
      </div>
    </form>
  </section>
  <section class="cms-panel" id="cms-panel-design" data-cms-admin hidden>
    <div class="cms-design-bar">
      <div class="cms-seg" id="cms-design-kind" role="tablist" aria-label="Page to design">
        <button type="button" class="is-active" data-kind="post">Post page</button>
        <button type="button" data-kind="posts">Post list (posts.html)</button>
      </div>
      <label class="cms-design-bar__field" id="cms-design-post-field">Preview with
        <select id="cms-design-post"></select>
      </label>
      <div class="cms-seg cms-seg--small" id="cms-design-device" aria-label="Preview width">
        <button type="button" class="is-active" data-device="desktop">Desktop</button>
        <button type="button" data-device="mobile">Mobile</button>
      </div>
    </div>
    <p class="muted" id="cms-design-help"></p>
    <p class="cms-design__page" id="cms-design-page" hidden>
      <button type="button" class="btn btn--primary btn--sm" id="cms-design-page-open">Edit posts.html as a page</button>
      <span class="muted" id="cms-design-page-note"></span>
    </p>
    <div class="cms-design">
      <div class="cms-design__controls">
        <h4>Layout</h4>
        <div id="cms-design-options" class="cms-design__options"></div>
        <p class="cms-design__note" id="cms-design-note" hidden></p>
        <div class="cms-design__actions">
          <button type="button" class="btn btn--primary btn--sm" id="cms-design-save">Save</button>
          <button type="button" class="btn btn--ghost btn--sm" id="cms-design-publish">Save and publish posts</button>
          <span class="muted cms-design__dirty" id="cms-design-dirty" hidden>Unsaved changes</span>
        </div>
        <details class="cms-design__code" id="cms-design-code">
          <summary>Edit the template code</summary>
          <p class="muted">For changes the options above don’t cover. The preview updates as you type. This is the same template as in the Library.</p>
          <div class="cms-seg cms-seg--small" id="cms-design-lang">
            <button type="button" class="is-active" data-lang="html">HTML</button>
            <button type="button" data-lang="css">CSS</button>
            <button type="button" data-lang="js">Script</button>
          </div>
          <div class="cms-design__editor" id="cms-design-editor"><textarea id="cms-design-textarea" spellcheck="false" rows="18"></textarea></div>
          <h5>Insert a field</h5>
          <p class="muted">Click to insert at the cursor in the HTML.</p>
          <div class="cms-design__fields" id="cms-design-fields"></div>
          <p><button type="button" class="btn btn--ghost btn--sm" id="cms-design-reset">Reset this template to the default</button></p>
        </details>
      </div>
      <div class="cms-design__preview" id="cms-design-preview">
        <iframe id="cms-design-frame" title="Preview" sandbox="allow-same-origin allow-scripts"></iframe>
      </div>
    </div>
  </section>
  <section class="cms-panel" id="cms-panel-sources" data-cms-admin hidden>
    <h3>Remote CMS cache</h3>
    <p class="muted">Fetch remote JSON. Entries stay in this plugin and can bind to block fields. Visitors only see published HTML.</p>
    <form id="cms-source-form" class="meta-form">
      <input type="hidden" id="cms-source-id">
      <div class="contact-form__field"><label for="cms-source-name">Source name</label><input type="text" id="cms-source-name" required></div>
      <div id="cms-source-remote">
        <div class="contact-form__field"><label for="cms-source-url">JSON URL</label><input type="url" id="cms-source-url" placeholder="https://example.com/api/posts"></div>
        <div class="contact-form__field"><label for="cms-source-list-path">List path</label><input type="text" id="cms-source-list-path" placeholder="data.items (blank if the root is an array)"></div>
        <div class="contact-form__field"><label for="cms-source-id-path">ID path</label><input type="text" id="cms-source-id-path" value="id"></div>
        <div class="contact-form__field"><label for="cms-source-mapping">Field mapping (JSON)</label><textarea id="cms-source-mapping" rows="6" placeholder='{"title":"title","body":"content.html"}'></textarea></div>
      </div>
      <div class="contact-form__actions">
        <button type="submit" class="btn btn--primary">Save source</button>
        <button type="button" class="btn btn--ghost" id="cms-source-sync">Sync now</button>
        <button type="button" class="btn btn--ghost" id="cms-source-delete">Delete</button>
      </div>
    </form>
    <ul class="events-list" id="cms-source-list"></ul>
    <h3>Cached entries</h3>
    <pre class="cms-entries" id="cms-entries">No source selected.</pre>
  </section>
  <div id="cms-post-preview-modal" class="cms-media cms-preview" hidden>
    <div class="cms-media__panel cms-preview__panel">
      <div class="cms-media__bar"><strong>Preview</strong><span class="cms-seg cms-seg--small" data-cms-devices role="group" aria-label="Preview width"><button type="button" class="is-active" data-device="desktop">Desktop</button><button type="button" data-device="tablet">Tablet</button><button type="button" data-device="mobile">Mobile</button></span><span class="muted" id="cms-preview-note">How the post will look on the site. Nothing is saved or published.</span><button type="button" class="btn btn--ghost btn--sm" id="cms-preview-close">Close</button></div>
      <iframe id="cms-preview-frame" title="Post preview" sandbox="allow-same-origin allow-scripts"></iframe>
    </div>
  </div>
  <div id="cms-media" class="cms-media" hidden>
    <div class="cms-media__panel">
      <div class="cms-media__bar"><strong>Media</strong><button type="button" class="btn btn--ghost btn--sm" id="cms-media-close">Close</button></div>
      <ul class="events-list" id="cms-media-list"></ul>
    </div>
  </div>
</div>
HTML;
    }

    private function bindHtml(): string
    {
        return <<<'HTML'
<div id="cms-bind" class="cms-bind">
  <h4>CMS cache</h4>
  <p class="muted" id="cms-bind-help">Select a block to bind it to the CMS.</p>
  <div class="contact-form__field">
    <label for="cms-bind-source">Source</label>
    <select id="cms-bind-source"></select>
  </div>
  <div class="contact-form__field" id="cms-bind-entry-field">
    <label for="cms-bind-entry">Entry</label>
    <select id="cms-bind-entry"></select>
  </div>
</div>
HTML;
    }

    /** @param list<array<string, mixed>> $rows */
    private function findById(array $rows, int $id): ?array
    {
        foreach ($rows as $row) {
            if ((int) ($row['id'] ?? 0) === $id) {
                return $row;
            }
        }
        return null;
    }

    /**
     * @param list<array<string, mixed>> $posts
     * @return list<array<string, mixed>>
     */
    private function sortedPosts(array $posts): array
    {
        usort($posts, static function (array $a, array $b): int {
            $ad = (string) ($a['published_at'] ?? $a['updated_at'] ?? '');
            $bd = (string) ($b['published_at'] ?? $b['updated_at'] ?? '');
            if ($ad === $bd) {
                return ((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0));
            }
            return $bd <=> $ad;
        });
        return $posts;
    }

    /**
     * @param list<array<string, mixed>> $posts
     * @return list<array<string, mixed>>
     */
    private function publishedPosts(array $posts): array
    {
        $published = [];
        $now = time();
        foreach ($this->sortedPosts($posts) as $post) {
            // A published post with a future date is scheduled: it goes live when the date passes.
            if (($post['status'] ?? '') === 'published' && !CmsPublish::isScheduled($post, $now)) {
                $published[] = $post;
            }
        }
        return $published;
    }

    private function lastmod(mixed $value): string
    {
        $text = substr(trim((string) $value), 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text)) {
            return $text;
        }
        return date('Y-m-d');
    }

    /** @return array{ok: false, error: string} */
    private function fail(string $message): array
    {
        return ['ok' => false, 'error' => $message];
    }
}
