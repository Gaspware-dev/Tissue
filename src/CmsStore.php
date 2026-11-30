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

    /** @return list<array<string, mixed>> */
    public function posts(): array
    {
        return $this->list('posts');
    }

    /** @param list<array<string, mixed>> $posts */
    public function savePosts(array $posts): void
    {
        $this->api->setOption('posts', array_values($posts));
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

    /**
     * Posts published before file names were stored keep {slug}.html, so their URLs stay.
     * Runs once.
     */
    public function migratePostFiles(): void
    {
        if ($this->api->option('post_files', 0) === 1) {
            return;
        }
        $posts = $this->posts();
        $changed = false;
        foreach ($posts as &$post) {
            if (($post['status'] ?? '') === 'published' && trim((string) ($post['file'] ?? '')) === '' && (string) ($post['slug'] ?? '') !== '') {
                $post['file'] = (string) $post['slug'];
                $changed = true;
            }
        }
        unset($post);
        if ($changed) {
            $this->savePosts($posts);
        }
        $this->api->setOption('post_files', 1);
    }

    public function allocatePostId(): int
    {
        return $this->allocate('next_post_id', $this->posts());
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
    private function list(string $key): array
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
