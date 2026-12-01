<?php

declare(strict_types=1);

/**
 * Plugin option lists for posts, sources, and cached entries.
 * The host may already have filled these from a legacy migration.
 */
class CmsStore
{
    public function __construct(private PluginApi $api)
    {
    }

    /** Posts live in Sneeze pages of the cms.post kind; one reader per request. */
    private static ?CmsPosts $pages = null;

    private static ?PluginApi $pagesApi = null;

    public function pages(): CmsPosts
    {
        if (self::$pages === null || self::$pagesApi !== $this->api) {
            self::$pages = new CmsPosts($this->api);
            self::$pagesApi = $this->api;
        }
        return self::$pages;
    }

    /** Forget the posts read this request, after something else changed pages. */
    public static function forgetPages(): void
    {
        self::$pages?->reset();
    }

    /** @return list<array<string, mixed>> posts that are not in the trash */
    public function posts(): array
    {
        return $this->pages()->posts();
    }

    /**
     * Store a list of posts: changed and new records are saved to their pages, and posts that
     * are no longer in the list move to the trash (the caller adds them to saveTrash()).
     *
     * @param list<array<string, mixed>> $posts
     * @return list<array<string, mixed>> the stored records, new ones with their page id
     */
    public function savePosts(array $posts): array
    {
        $pages = $this->pages();
        $current = [];
        foreach ([...$pages->posts(), ...$pages->trash()] as $post) {
            $current[(int) $post['id']] = $post;
        }
        $kept = [];
        $out = [];
        foreach ($posts as $post) {
            $id = (int) ($post['id'] ?? 0);
            $previous = $current[$id] ?? null;
            if ($previous !== null && $previous['trashed_at'] === null
                && $pages->pageData($previous, $previous) === $pages->pageData($post, $previous)) {
                $kept[$id] = true;
                $out[] = $previous;
                continue;
            }
            $saved = $pages->save($previous === null ? ['id' => 0] + $post : $post, $previous);
            $kept[(int) $saved['id']] = true;
            $out[] = $saved;
        }
        foreach ($current as $id => $post) {
            if (!isset($kept[$id]) && $post['trashed_at'] === null) {
                $pages->trashPost($id, date('Y-m-d H:i:s'));
            }
        }
        return $out;
    }

    /** Posts in the trash, each with trashed_at. They are off the site and purged after TRASH_DAYS. */
    public const TRASH_DAYS = 30;

    /** @return list<array<string, mixed>> */
    public function trash(): array
    {
        return $this->pages()->trash();
    }

    /**
     * Store the trash: posts no longer in it are deleted for good, unless they were restored.
     *
     * @param list<array<string, mixed>> $posts
     */
    public function saveTrash(array $posts): void
    {
        $keep = [];
        foreach ($posts as $post) {
            $keep[(int) ($post['id'] ?? 0)] = true;
        }
        foreach ($this->pages()->trash() as $post) {
            if (!isset($keep[(int) $post['id']])) {
                $this->pages()->purge((int) $post['id']);
            }
        }
    }

    /**
     * Revisions saved by versions before 3.0, newest first. 3.0 moves them into Sneeze's page
     * history (see CmsMigrate); until then they stay in the rev_{id} options.
     *
     * @return list<array<string, mixed>>
     */
    public function revisions(int $postId): array
    {
        return $postId > 0 ? $this->list('rev_' . $postId) : [];
    }

    /** Saved versions older versions kept per post. Sneeze's page history keeps them now. */
    public const REVISIONS_KEEP = 25;

    public function dropRevisions(int $postId): void
    {
        if ($postId > 0) {
            $this->api->setOption('rev_' . $postId, null);
        }
    }

    /** Fields a revision keeps: what the editor shows, not the file name or ids. */
    public const REVISION_FIELDS = ['title', 'slug', 'status', 'body_html', 'excerpt', 'featured_image', 'author_name', 'author_url', 'categories', 'tags', 'series', 'pinned', 'published_at', 'seo_title', 'seo_description', 'og_image', 'canonical_url', 'robots'];

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function revisionFields(array $post): array
    {
        $out = [];
        foreach (self::REVISION_FIELDS as $field) {
            $value = $post[$field] ?? null;
            if ($field === 'pinned') {
                $value = !empty($value);
            } elseif ($field === 'categories' || $field === 'tags') {
                $value = self::stringList($value ?? []);
            } elseif ($field === 'body_html' && ($value ?? '') === '' && ($post['body_markdown'] ?? '') !== '') {
                $value = CmsMarkdown::toHtml((string) $post['body_markdown']);
            } else {
                $value = $value === null ? '' : (string) $value;
            }
            $out[$field] = $value;
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function sources(): array
    {
        return $this->list('sources');
    }

    /** @param list<array<string, mixed>> $sources */
    public function saveSources(array $sources): void
    {
        $this->api->setOption('sources', array_values($sources));
    }

    /** @return list<array<string, mixed>> */
    public function entries(): array
    {
        return $this->list('entries');
    }

    /** @param list<array<string, mixed>> $entries */
    public function saveEntries(array $entries): void
    {
        $this->api->setOption('entries', array_values($entries));
    }

    /** @return array<string, mixed> */
    public function ensureBuiltin(): array
    {
        foreach ($this->sources() as $source) {
            if (($source['adapter'] ?? '') === 'builtin_posts') {
                return $source;
            }
        }
        $source = [
            'id' => $this->allocate('next_source_id', $this->sources()),
            'name' => 'Built-in posts',
            'adapter' => 'builtin_posts',
            'config' => [],
            'last_synced_at' => null,
            'last_error' => null,
        ];
        $sources = $this->sources();
        $sources[] = $source;
        $this->saveSources($sources);
        return $source;
    }

    public function allocateSourceId(): int
    {
        return $this->allocate('next_source_id', $this->sources());
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function allocate(string $key, array $rows): int
    {
        $next = $this->api->option($key, null);
        if (is_int($next)) {
            $id = $next;
        } elseif (is_numeric($next)) {
            $id = (int) $next;
        } else {
            $max = 0;
            foreach ($rows as $row) {
                $max = max($max, (int) ($row['id'] ?? 0));
            }
            $id = $max + 1;
        }
        if ($id < 1) {
            $id = 1;
        }
        $this->api->setOption($key, $id + 1);
        return $id;
    }

    /** @return list<array<string, mixed>> */
    public function list(string $key): array
    {
        $value = $this->api->option($key, []);
        if (!is_array($value) || !array_is_list($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }
        return $out;
    }

    public function upsertEntry(int $sourceId, string $externalId, array $data, string $syncedAt): void
    {
        $entries = $this->entries();
        $found = false;
        foreach ($entries as &$entry) {
            if ((int) ($entry['source_id'] ?? 0) === $sourceId && (string) ($entry['external_id'] ?? '') === $externalId) {
                $entry['data'] = $data;
                $entry['synced_at'] = $syncedAt;
                $entry['external_id'] = $externalId;
                $entry['source_id'] = $sourceId;
                $found = true;
                break;
            }
        }
        unset($entry);
        if (!$found) {
            $entries[] = [
                'source_id' => $sourceId,
                'external_id' => $externalId,
                'data' => $data,
                'synced_at' => $syncedAt,
            ];
        }
        $this->saveEntries($entries);
    }

    public function removeEntry(int $sourceId, string $externalId): void
    {
        $entries = [];
        foreach ($this->entries() as $entry) {
            if ((int) ($entry['source_id'] ?? 0) === $sourceId && (string) ($entry['external_id'] ?? '') === $externalId) {
                continue;
            }
            $entries[] = $entry;
        }
        $this->saveEntries($entries);
    }

    /**
     * @param list<array{external_id: string, data: array<string, mixed>}> $rows
     */
    public function replaceSourceEntries(int $sourceId, array $rows, string $syncedAt): void
    {
        $keep = [];
        foreach ($this->entries() as $entry) {
            if ((int) ($entry['source_id'] ?? 0) !== $sourceId) {
                $keep[] = $entry;
            }
        }
        foreach ($rows as $row) {
            $keep[] = [
                'source_id' => $sourceId,
                'external_id' => (string) $row['external_id'],
                'data' => $row['data'],
                'synced_at' => $syncedAt,
            ];
        }
        $this->saveEntries($keep);
    }

    public function removeSourceEntries(int $sourceId): void
    {
        $keep = [];
        foreach ($this->entries() as $entry) {
            if ((int) ($entry['source_id'] ?? 0) === $sourceId) {
                continue;
            }
            $keep[] = $entry;
        }
        $this->saveEntries($keep);
    }

    /**
     * Same slug the host stores for a block type: non-alphanumerics become hyphens.
     * cms_entry and cms-entry are one type.
     */
    public static function blockSlug(string $slug): string
    {
        $slug = strtolower(trim($slug));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        return trim($slug, '-');
    }

    public static function isListSlug(string $slug): bool
    {
        return self::blockSlug($slug) === 'cms-list';
    }

    /** @param list<string> $existingSlugs */
    public static function blockTypePresent(array $existingSlugs, string $wanted): bool
    {
        $wantedKey = self::blockSlug($wanted);
        if ($wantedKey === '') {
            return false;
        }
        foreach ($existingSlugs as $slug) {
            if ($slug === $wanted || self::blockSlug($slug) === $wantedKey) {
                return true;
            }
        }
        return false;
    }

    public static function slugify(string $slug, string $title): string
    {
        $slug = trim($slug);
        if ($slug === '') {
            $slug = $title;
        }
        $slug = strtolower($slug);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? $slug;
        $slug = trim($slug, '-');
        if ($slug === '') {
            $slug = 'post';
        }
        return $slug;
    }

    /** @param mixed $value */
    public static function stringList(mixed $value): array
    {
        if (is_string($value)) {
            $value = preg_split('/\s*,\s*/', $value) ?: [];
        }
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
        return array_values(array_unique($out));
    }
}
