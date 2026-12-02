<?php

declare(strict_types=1);

/**
 * Files in posts/ that have no post, and posts whose file is gone: lists them and lets the
 * admin adopt a file as a post, delete it, or keep it as it is. Used by CmsPlugin, which owns
 * the helpers this trait calls.
 */
trait CmsOrphanFeatures
{
    private const ORPHANS_IGNORED = 'orphans_ignored';

    private function registerOrphans(PluginApi $api): void
    {
        $api->route('GET', 'posts/orphans', function () use ($api): array {
            return $this->orphanReport($api);
        });

        // body: action = adopt | delete | ignore | unignore | rebuild; files = base names (no .html);
        // ids = post ids for rebuild.
        $api->route('POST', 'posts/orphans', function (array $body) use ($api): array {
            $action = (string) ($body['action'] ?? '');
            if (!in_array($action, ['adopt', 'delete', 'ignore', 'unignore', 'rebuild'], true)) {
                return $this->fail('Unknown action');
            }
            $result = $action === 'rebuild'
                ? $this->orphanRebuild($api, array_map('intval', (array) ($body['ids'] ?? [])))
                : $this->orphanAct($api, $action, array_values(array_filter(array_map('strval', (array) ($body['files'] ?? [])))));
            return $result + ['report' => $this->orphanReport($api)];
        });
    }

    /** @return list<string> base names of posts that exist, in the trash too */
    private function ownedNames(PluginApi $api): array
    {
        $store = new CmsStore($api);
        $names = [];
        foreach (array_merge($store->posts(), $store->trash()) as $post) {
            $names[] = CmsPublish::postFile($post);
            $names[] = (string) ($post['slug'] ?? '');
        }
        return array_values(array_unique(array_filter($names, static fn (string $n): bool => $n !== '')));
    }

    /**
     * @return array{files: list<array<string, mixed>>, missing: list<array<string, mixed>>}
     */
    private function orphanReport(PluginApi $api): array
    {
        $items = $api->listSiteFiles('posts');
        $ignored = array_map('strval', (array) $api->option(self::ORPHANS_IGNORED, []));
        $written = array_map('strval', (array) $api->option('written_files', []));
        $siteUrl = static fn (string $path): string => $api->publicPath($path);
        $files = [];
        foreach (CmsScan::orphanFiles($items, $this->ownedNames($api), $written, $ignored) as $row) {
            $path = 'posts/' . $row['name'] . '.html';
            $title = '';
            $date = '';
            $kind = $row['written'] ? 'leftover' : 'file';
            if ($row['size'] <= CmsScan::MAX_BYTES) {
                try {
                    $html = (string) $api->readSiteFile($path);
                    if (CmsScan::looksLikeCmsOutput($html)) {
                        $kind = 'leftover';
                    }
                    $parsed = CmsScan::parse($html, $row['name'] . '.html', $row['modified'] ?: time(), $siteUrl);
                    $title = (string) ($parsed['title'] ?? '');
                    $date = (string) ($parsed['published_at'] ?? '');
                } catch (Throwable) {
                    // Unreadable: still listed by name.
                }
            }
            $files[] = [
                'name' => $row['name'],
                'path' => $path,
                'url' => $siteUrl($path),
                'title' => $title !== '' ? $title : $row['name'],
                'published_at' => $date,
                'size' => $row['size'],
                'kind' => $kind,
                'ignored' => $row['ignored'],
            ];
        }

        $present = [];
        foreach ($items as $item) {
            if (($item['type'] ?? '') === 'file') {
                $present[(string) ($item['name'] ?? '')] = true;
            }
        }
        $missing = [];
        foreach ((new CmsStore($api))->posts() as $post) {
            $file = CmsPublish::postFile($post);
            if ($file === '' || $post['page_status'] !== 'published' || isset($present[$file . '.html'])) {
                continue;
            }
            $missing[] = ['id' => (int) $post['id'], 'title' => (string) $post['title'], 'path' => 'posts/' . $file . '.html'];
        }
        return ['files' => $files, 'missing' => $missing];
    }

    /**
     * @param list<string> $names
     * @return array<string, mixed>
     */
    private function orphanAct(PluginApi $api, string $action, array $names): array
    {
        // Only files that are orphans now can be touched, whatever the request names.
        $known = [];
        foreach ($this->orphanReport($api)['files'] as $row) {
            $known[$row['name']] = $row;
        }
        $names = array_values(array_unique(array_filter($names, static fn (string $n): bool => isset($known[$n]))));
        if ($names === []) {
            return $this->fail('Those files are not orphans any more');
        }
        $done = 0;
        $errors = [];
        $ignored = array_map('strval', (array) $api->option(self::ORPHANS_IGNORED, []));
        $store = new CmsStore($api);
        foreach ($names as $name) {
            $path = 'posts/' . $name . '.html';
            try {
                if ($action === 'delete') {
                    $api->removeSiteFile($path);
                    $ignored = array_values(array_diff($ignored, [$name]));
                } elseif ($action === 'ignore') {
                    $ignored[] = $name;
                } elseif ($action === 'unignore') {
                    $ignored = array_values(array_diff($ignored, [$name]));
                } else {
                    $error = $this->adoptFile($api, $store, $name);
                    if ($error !== null) {
                        $errors[] = $name . ': ' . $error;
                        continue;
                    }
                    $ignored = array_values(array_diff($ignored, [$name]));
                }
                $done++;
            } catch (Throwable $e) {
                $errors[] = $name . ': ' . $e->getMessage();
            }
        }
        $api->setOption(self::ORPHANS_IGNORED, array_values(array_unique($ignored)));
        $this->resetCaches();
        if ($done > 0 && $action !== 'ignore' && $action !== 'unignore') {
            if ($action === 'delete') {
                $this->scanned = null;
                $this->syncPublication($api);
            }
            $verb = $action === 'delete' ? 'Deleted' : 'Adopted';
            $api->audit('orphans_' . $action, $done . ' files', [
                'label' => $verb . ' ' . $done . ' orphan ' . ($done === 1 ? 'file' : 'files') . ' in posts/',
                'files' => $names,
            ]);
        }
        $this->scanned = null;
        return ['done' => $done, 'errors' => $errors];
    }

    /** Makes a post from a file in posts/, keeping its address. Null on success, else why not. */
    private function adoptFile(PluginApi $api, CmsStore $store, string $name): ?string
    {
        $path = 'posts/' . $name . '.html';
        $html = (string) $api->readSiteFile($path);
        $info = (array) $api->listSiteFiles('posts');
        $modified = time();
        foreach ($info as $item) {
            if (($item['name'] ?? '') === $name . '.html') {
                $modified = (int) ($item['modified'] ?? $modified);
            }
        }
        $siteUrl = static fn (string $p): string => $api->publicPath($p);
        $parsed = CmsScan::parse($html, $name . '.html', $modified, $siteUrl);
        if ($parsed === null) {
            // A hidden page: adopt it, keeping it out of search engines.
            $parsed = CmsScan::parse(preg_replace('/<meta[^>]+robots[^>]*>/i', '', $html) ?? $html, $name . '.html', $modified, $siteUrl);
        }
        if ($parsed === null) {
            return 'Could not read the file';
        }
        $noindex = str_contains(strtolower($html), 'noindex');
        $form = [
            'title' => $parsed['title'],
            'slug' => CmsStore::slugify($name, (string) $parsed['title']),
            'status' => 'published',
            'published_at' => $parsed['published_at'],
            'excerpt' => $parsed['excerpt'],
            'featured_image' => $parsed['featured_image'],
            'author_name' => $parsed['author_name'],
            'categories' => $parsed['categories'],
            'tags' => $parsed['tags'],
            'body_html' => CmsScan::bodyHtml($html),
            'robots' => $noindex ? 'noindex,follow' : '',
        ];
        $posts = $store->posts();
        $taken = array_flip(array_map(static fn (array $p): string => (string) ($p['slug'] ?? ''), $posts));
        $base = $form['slug'];
        for ($n = 2; isset($taken[$form['slug']]); $n++) {
            $form['slug'] = $base . '-' . $n;
        }
        $record = $this->buildRecord($api, $store, $posts, $form, false);
        if (isset($record['error'])) {
            return (string) $record['error'];
        }
        // The file name is the address visitors know; the page takes it over.
        $record['file'] = $name;
        $saved = $store->pages()->save($record, null);
        $this->resetCaches();
        $this->scanned = null;
        $this->syncPublication($api);
        $store->pages()->reset();
        return $saved === [] ? 'Could not save the post' : null;
    }

    /**
     * @param list<int> $ids
     * @return array<string, mixed>
     */
    private function orphanRebuild(PluginApi $api, array $ids): array
    {
        $live = [];
        foreach ((new CmsStore($api))->posts() as $post) {
            if (in_array((int) $post['id'], $ids, true) && $post['page_status'] === 'published') {
                $live[] = (int) $post['id'];
            }
        }
        if ($live === []) {
            return $this->fail('Nothing to rebuild');
        }
        try {
            $api->rebuildPages(['ids' => $live]);
        } catch (Throwable $e) {
            return $this->fail($e->getMessage());
        }
        $api->audit('orphans_rebuild', count($live) . ' posts', ['label' => 'Rebuilt ' . count($live) . ' ' . (count($live) === 1 ? 'post' : 'posts') . ' with a missing file', 'post_ids' => $live]);
        return ['done' => count($live), 'errors' => []];
    }
}
