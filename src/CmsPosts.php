<?php

declare(strict_types=1);

/**
 * Posts as Sneeze pages of the plugin's own kind (cms.post, Plugin API 6). A post is an ordinary
 * page under posts/: Sneeze publishes it, lists it in the sitemap, search and llms.txt, keeps its
 * history, comments, review and redirects. The studio hides these pages from the Pages list, and
 * Simple mode opens them in the CMS post editor.
 *
 * The rest of the plugin keeps working with post records (the array shape posts had when they
 * lived in the plugin options). This class turns pages into records and records into pages.
 */
final class CmsPosts
{
    /** Kind id as the plugin declares it and as Sneeze stores it. */
    public const KIND_ID = 'post';
    public const KIND = 'cms.post';

    /** The block that holds a post body: the one block Simple mode edits. */
    public const BODY_BLOCK = 'cms-post-body';
    public const BODY_FIELD = 'body';

    /** Page meta keys a post keeps besides the page's own fields. */
    public const META_KEYS = [
        'status', 'published_at', 'file', 'slug', 'excerpt', 'image', 'author', 'author_url', 'category', 'tags',
        'series', 'pinned', 'robots', 'updated_by', 'updated_at', 'trashed_at', 'legacy_id', 'redirect_id',
    ];

    /** @var list<array<string, mixed>>|null post pages that are not archived, this request */
    private ?array $live = null;

    /** @var list<array<string, mixed>>|null archived post pages (the trash), this request */
    private ?array $trashed = null;

    /** @var array<int, string> page bodies by page id, this request */
    private array $bodies = [];

    public function __construct(private PluginApi $api)
    {
    }

    /**
     * Declare the kind. Call from boot(), after the Post template and the body block type exist.
     */
    public static function register(PluginApi $api, int $templateId): void
    {
        $spec = [
            'id' => self::KIND_ID,
            'label' => 'Post',
            'plural' => 'Posts',
            'prefix' => CmsPublish::POSTS_PREFIX,
            'editor' => ['simple' => 'workspace:cms#post-{id}', 'pro' => 'canvas'],
            'listed' => ['pages' => false, 'tree' => false, 'dashboard' => true, 'link_picker' => true, 'nav_picker' => false],
            'body' => ['simple_block' => self::BODY_BLOCK, 'simple_field' => self::BODY_FIELD],
        ];
        if ($templateId > 0) {
            $spec['template_id'] = $templateId;
        }
        $api->pageKind($spec);
    }

    /** Forget what this request has read. */
    public function reset(): void
    {
        $this->live = null;
        $this->trashed = null;
        $this->bodies = [];
        $this->records = [];
    }

    /** @return list<array<string, mixed>> posts that are not in the trash */
    public function posts(): array
    {
        $this->load();
        return array_map(fn (array $page): array => $this->cached($page), $this->live ?? []);
    }

    /** @return list<array<string, mixed>> posts in the trash, each with trashed_at */
    public function trash(): array
    {
        $this->load();
        return array_map(fn (array $page): array => $this->cached($page), $this->trashed ?? []);
    }

    /** @return array<string, mixed>|null one post, in the trash or not */
    public function find(int $id): ?array
    {
        $this->load();
        foreach ([...($this->live ?? []), ...($this->trashed ?? [])] as $page) {
            if ((int) $page['id'] === $id) {
                return $this->cached($page);
            }
        }
        return null;
    }

    /** @var array<int, array<string, mixed>> records built this request, by page id */
    private array $records = [];

    /**
     * @param array<string, mixed> $page
     * @return array<string, mixed>
     */
    private function cached(array $page): array
    {
        $id = (int) $page['id'];
        return $this->records[$id] ??= $this->record($page);
    }

    private function load(): void
    {
        if ($this->live !== null) {
            return;
        }
        $this->live = [];
        $this->trashed = [];
        foreach ($this->api->pages(['kind' => self::KIND]) as $page) {
            if (!is_array($page) || (string) ($page['page_kind'] ?? self::KIND) !== self::KIND) {
                continue;
            }
            if (($page['archived_at'] ?? null) !== null) {
                $this->trashed[] = $page;
            } else {
                $this->live[] = $page;
            }
        }
    }

    /**
     * A post page as a post record.
     *
     * @param array<string, mixed> $page a pages() row with meta
     * @return array<string, mixed>
     */
    public function record(array $page): array
    {
        $id = (int) $page['id'];
        $meta = is_array($page['meta'] ?? null) ? $page['meta'] : [];
        $slug = (string) ($page['slug'] ?? '');
        $file = trim((string) ($meta['file'] ?? ''));
        if ($file === '' && !empty($page['slug_locked']) && str_starts_with($slug, CmsPublish::POSTS_PREFIX)) {
            $file = substr($slug, strlen(CmsPublish::POSTS_PREFIX));
        }
        $status = (string) ($meta['status'] ?? '');
        if ($status !== 'published' && $status !== 'draft') {
            $status = ($page['status'] ?? '') === 'published' || ($page['publish_at'] ?? null) !== null ? 'published' : 'draft';
        }
        $publishedAt = trim((string) ($meta['published_at'] ?? ''));
        if ($publishedAt === '' && ($page['publish_at'] ?? null) !== null) {
            $publishedAt = self::localTime((string) $page['publish_at']);
        }
        if ($publishedAt === '' && $status === 'published' && ($page['published_at'] ?? null) !== null) {
            $publishedAt = self::localTime((string) $page['published_at']);
        }
        $robots = trim((string) ($meta['robots'] ?? ''));
        if ($robots === '') {
            // A shared draft is noindex only because of the link, not by the author's choice.
            $robots = !empty($page['noindex']) && trim((string) ($meta['share_token'] ?? '')) === '' ? 'noindex,follow' : 'index,follow';
        }
        $record = [
            'id' => $id,
            'page_id' => $id,
            'title' => (string) ($page['title'] ?? ''),
            'slug' => trim((string) ($meta['slug'] ?? '')) ?: CmsStore::slugify('', (string) ($page['title'] ?? '')),
            'file' => $file === '' ? null : $file,
            'body_markdown' => '',
            'body_html' => $this->body($id),
            'excerpt' => (string) ($meta['excerpt'] ?? ''),
            'featured_image' => (string) ($meta['image'] ?? ''),
            'author_name' => (string) ($meta['author'] ?? ''),
            'author_url' => (string) ($meta['author_url'] ?? ''),
            'categories' => CmsStore::stringList((string) ($meta['category'] ?? '')),
            'tags' => CmsStore::stringList((string) ($meta['tags'] ?? '')),
            'series' => (string) ($meta['series'] ?? ''),
            'pinned' => !empty($meta['pinned']),
            'audio_url' => (string) ($meta['audio'] ?? ''),
            'audio_duration' => (string) ($meta['duration'] ?? ''),
            'episode' => (int) ($meta['episode'] ?? 0),
            'announced' => is_array($meta['announced'] ?? null) ? $meta['announced'] : [],
            'coauthors' => CmsStore::stringList((string) ($meta['coauthors'] ?? '')),
            'priority' => (string) ($meta['priority'] ?? ''),
            'password' => (string) ($meta['password'] ?? ''),
            'private' => (string) ($meta['password'] ?? '') !== '',
            'share_token' => (string) ($meta['share_token'] ?? ''),
            'translation_group' => (int) ($page['translation_group'] ?? 0),
            'post_type' => in_array((string) ($meta['type'] ?? ''), ['link', 'note'], true) ? (string) $meta['type'] : 'article',
            'link_url' => (string) ($meta['link'] ?? ''),
            'status' => $status,
            'published_at' => $publishedAt === '' ? null : $publishedAt,
            'seo_title' => (string) ($page['seo_title'] ?? ''),
            'seo_description' => (string) ($page['seo_description'] ?? ''),
            'og_image' => (string) ($page['og_image'] ?? ''),
            'canonical_url' => (string) ($page['canonical_url'] ?? ''),
            'robots' => $robots,
            'created_at' => (string) ($page['created_at'] ?? ''),
            'updated_at' => trim((string) ($meta['updated_at'] ?? '')) ?: (string) ($page['updated_at'] ?? ''),
            'updated_by' => (string) ($meta['updated_by'] ?? ''),
            'trashed_at' => ($page['archived_at'] ?? null) !== null ? (trim((string) ($meta['trashed_at'] ?? '')) ?: self::localTime((string) $page['archived_at'])) : null,
            'legacy_id' => (int) ($meta['legacy_id'] ?? 0),
            'lang' => (string) ($page['lang'] ?? ''),
            'page_slug' => $slug,
            'page_status' => (string) ($page['status'] ?? 'draft'),
            'page_published_at' => $page['published_at'] ?? null,
            'page_publish_at' => $page['publish_at'] ?? null,
            'slug_locked' => !empty($page['slug_locked']),
            'redirect_id' => (int) ($meta['redirect_id'] ?? 0),
        ];
        if ($record['private']) {
            // Search text and previews must not carry what the password protects.
            $record['body_text'] = '';
            $record['robots'] = 'noindex,nofollow';
        }
        return $record;
    }

    private function body(int $id): string
    {
        if (!array_key_exists($id, $this->bodies)) {
            try {
                $this->bodies[$id] = $this->api->pageBody($id);
            } catch (Throwable) {
                $this->bodies[$id] = '';
            }
        }
        return $this->bodies[$id];
    }

    /**
     * Create or update the page behind a record. Returns the record as stored, with its page id.
     *
     * @param array<string, mixed> $record
     * @param array<string, mixed>|null $previous the stored record before this save
     * @return array<string, mixed>
     */
    public function save(array $record, ?array $previous = null): array
    {
        $id = (int) ($record['id'] ?? 0);
        $data = $this->pageData($record, $previous);
        if ($previous !== null && $previous['trashed_at'] !== null) {
            $this->api->restorePage($id);
        }
        if ($id > 0 && $previous !== null) {
            // Rewriting an unchanged body would replace the block and fill the history for nothing.
            if ($data['body_html'] === (string) ($previous['body_html'] ?? '')) {
                unset($data['body_html']);
            }
            if ($data['slug'] === ($previous['page_slug'] ?? '')) {
                unset($data['slug']);
            } else {
                $data['slug'] = $this->freeSlug((string) $data['slug'], $id);
            }
            $page = $this->api->updatePage($id, $data);
        } else {
            $data['slug'] = $this->freeSlug((string) $data['slug'], 0);
            $page = $this->api->createPage($data);
            $id = (int) $page['id'];
            // createPage() does not take a schedule; updatePage() does.
            if ($data['publish_at'] !== null) {
                $this->api->updatePage($id, ['publish_at' => $data['publish_at']]);
            }
        }
        $this->reset();
        return $this->find($id) ?? $record;
    }

    /**
     * What createPage()/updatePage() get for a record.
     *
     * @param array<string, mixed> $record
     * @param array<string, mixed>|null $previous
     * @return array<string, mixed>
     */
    public function pageData(array $record, ?array $previous): array
    {
        $status = ($record['status'] ?? '') === 'published' ? 'published' : 'draft';
        $robots = trim((string) ($record['robots'] ?? '')) ?: 'index,follow';
        $file = trim((string) ($record['file'] ?? ''));
        $locked = (bool) ($previous['slug_locked'] ?? false);
        if ($locked) {
            $slug = (string) $previous['page_slug'];
        } elseif ($file !== '') {
            $slug = CmsPublish::POSTS_PREFIX . $file;
        } else {
            $slug = (string) ($previous['page_slug'] ?? '') ?: CmsPublish::POSTS_PREFIX . 'draft-' . CmsStore::slugify((string) ($record['slug'] ?? ''), (string) ($record['title'] ?? ''));
        }
        $scheduled = $status === 'published' && CmsPublish::isScheduled($record);
        $stamp = CmsPublish::timestamp($record['published_at'] ?? null);
        $title = (string) ($record['title'] ?? '');
        $private = trim((string) ($record['password'] ?? '')) !== '';
        $shared = trim((string) ($record['share_token'] ?? '')) !== '';
        if ($private || $shared) {
            $robots = 'noindex,nofollow';
        }
        $out = [
            'kind' => self::KIND,
            'title' => $title,
            'slug' => $slug,
            'seo_title' => trim((string) ($record['seo_title'] ?? '')) ?: $title,
            'seo_description' => (string) ($record['seo_description'] ?? ''),
            'og_image' => (string) ($record['og_image'] ?? ''),
            'canonical_url' => (string) ($record['canonical_url'] ?? ''),
            'noindex' => str_contains($robots, 'noindex'),
            'publish_at' => $scheduled && $stamp !== null ? gmdate('Y-m-d H:i:s', $stamp) : null,
            'body_html' => (string) ($record['body_html'] ?? ''),
            'meta' => [
                'status' => $status,
                'published_at' => ($record['published_at'] ?? null) ?: null,
                'file' => $file === '' ? null : $file,
                'slug' => (string) ($record['slug'] ?? '') ?: null,
                'excerpt' => (string) ($record['excerpt'] ?? '') ?: null,
                'image' => (string) ($record['featured_image'] ?? '') ?: null,
                'author' => (string) ($record['author_name'] ?? '') ?: null,
                'author_url' => (string) ($record['author_url'] ?? '') ?: null,
                'category' => implode(', ', CmsStore::stringList($record['categories'] ?? [])) ?: null,
                'tags' => implode(', ', CmsStore::stringList($record['tags'] ?? [])) ?: null,
                'series' => (string) ($record['series'] ?? '') ?: null,
                'pinned' => !empty($record['pinned']) ? true : null,
                'audio' => trim((string) ($record['audio_url'] ?? '')) ?: null,
                'duration' => trim((string) ($record['audio_duration'] ?? '')) ?: null,
                'episode' => (int) ($record['episode'] ?? 0) > 0 ? (int) $record['episode'] : null,
                'coauthors' => implode(', ', CmsStore::stringList($record['coauthors'] ?? [])) ?: null,
                'priority' => (string) ($record['priority'] ?? '') ?: null,
                'password' => trim((string) ($record['password'] ?? '')) ?: null,
                'share_token' => trim((string) ($record['share_token'] ?? '')) ?: null,
                'type' => in_array((string) ($record['post_type'] ?? ''), ['link', 'note'], true) ? (string) $record['post_type'] : null,
                'link' => (string) ($record['link_url'] ?? '') ?: null,
                'robots' => $robots === 'index,follow' ? null : $robots,
                'updated_by' => (string) ($record['updated_by'] ?? '') ?: null,
                'updated_at' => (string) ($record['updated_at'] ?? '') ?: null,
                'legacy_id' => (int) ($record['legacy_id'] ?? 0) > 0 ? (int) $record['legacy_id'] : null,
            ],
        ];
        // Sneeze stops the request on an unknown language, so only known ones are sent.
        $codes = $this->languageCodes();
        $lang = trim((string) ($record['lang'] ?? ''));
        if ($lang !== '' && in_array($lang, $codes, true)) {
            $out['lang'] = $lang;
            if (array_key_exists('translation_of', $record) && $record['translation_of'] !== null && (int) $record['translation_of'] !== (int) ($previous['id'] ?? 0)) {
                $out['translation_of'] = (int) $record['translation_of'];
            }
        }
        return $out;
    }

    /** @return list<string> the site's language codes, none on a single-language site */
    public function languageCodes(): array
    {
        try {
            $languages = $this->api->languages();
        } catch (Throwable) {
            return [];
        }
        if (empty($languages['enabled'])) {
            return [];
        }
        return array_values(array_map(static fn(array $item): string => (string) $item['code'], (array) ($languages['items'] ?? [])));
    }

    /** An address no other page has, adding -2, -3 and so on. */
    public function freeSlug(string $slug, int $exceptId): string
    {
        $taken = [];
        foreach ([...$this->api->pages(), ...$this->api->pages(['kind' => self::KIND])] as $page) {
            if (is_array($page) && (int) ($page['id'] ?? 0) !== $exceptId) {
                $taken[(string) ($page['slug'] ?? '')] = true;
            }
        }
        $base = $slug;
        for ($n = 2; isset($taken[$slug]); $n++) {
            $slug = $base . '-' . $n;
        }
        return $slug;
    }

    /** Move a post to the trash: an archived page with trashed_at. */
    public function trashPost(int $id, string $at): void
    {
        $this->api->setPageMeta($id, 'trashed_at', $at);
        $this->api->archivePage($id);
        $this->reset();
    }

    /** Delete a post in the trash for good. */
    public function purge(int $id): void
    {
        $this->api->deletePage($id);
        $this->reset();
    }

    /**
     * Take a published post page off the site and keep it as a draft. Sneeze has no plain unpublish
     * for plugins, so this archives and restores the page.
     */
    public function unpublish(int $id): void
    {
        $this->api->archivePage($id);
        $this->api->restorePage($id);
        $this->reset();
    }

    /** UTC "Y-m-d H:i:s" from Sneeze as a time in this server's zone, the way posts store dates. */
    public static function localTime(string $utc): string
    {
        $utc = trim($utc);
        if ($utc === '') {
            return '';
        }
        try {
            $at = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
        } catch (Throwable) {
            return '';
        }
        return $at->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    }

    /** A Sneeze snapshot of a post for importCheckpoint(). */
    public static function snapshot(array $post, int $bodyTypeId, int $templateId): array
    {
        $title = (string) ($post['title'] ?? '');
        $body = (string) ($post['body_html'] ?? '');
        if ($body === '' && (string) ($post['body_markdown'] ?? '') !== '') {
            $body = CmsMarkdown::toHtml((string) $post['body_markdown']);
        }
        return [
            'version' => 1,
            'page' => [
                'title' => $title,
                'template_id' => $templateId,
                'seo_title' => trim((string) ($post['seo_title'] ?? '')) ?: $title,
                'seo_description' => (string) ($post['seo_description'] ?? ''),
                'og_image' => (string) ($post['og_image'] ?? ''),
                'canonical_url' => (string) ($post['canonical_url'] ?? ''),
                'noindex' => str_contains((string) ($post['robots'] ?? ''), 'noindex'),
            ],
            'blocks' => [[
                'block_type_id' => $bodyTypeId,
                'slot' => 'content',
                'data' => [self::BODY_FIELD => $body],
                'children' => [],
            ]],
        ];
    }

    /** The body block type's definition: a rich text field written out as it is. */
    public static function bodyBlockType(): array
    {
        return [
            'name' => 'Post body',
            'slug' => self::BODY_BLOCK,
            'category' => 'cms',
            'icon' => '¶',
            'schema' => [
                'fields' => [
                    ['name' => self::BODY_FIELD, 'label' => 'Body', 'type' => 'richtext'],
                ],
                'slots' => [],
            ],
            'html' => '<div class="cms-post-body">{{{body}}}</div>',
            'css' => '',
            'js' => '',
        ];
    }
}
