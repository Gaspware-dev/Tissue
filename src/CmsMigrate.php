<?php

declare(strict_types=1);

/**
 * Moves posts from the plugin options (versions before 3.0) into Sneeze pages of the cms.post
 * kind, once. Each post keeps its address: a post that was live gets a locked page slug equal to
 * its file name. Saved revisions become entries in the page history (importCheckpoint), and posts
 * in the trash become archived pages. The old options are kept in legacy_posts as a backup.
 *
 * Every post is moved on its own and remembered in migrated_ids, so a request that stops halfway
 * carries on where it left off.
 */
final class CmsMigrate
{
    public const DONE = 3;

    public static function needed(PluginApi $api): bool
    {
        return (int) $api->option('posts_version', 0) < self::DONE;
    }

    /** @return int how many posts moved */
    public static function run(PluginApi $api, CmsStore $store, int $bodyTypeId, int $templateId): int
    {
        if (!self::needed($api)) {
            return 0;
        }
        $legacy = $store->list('posts');
        $trash = $store->list('trash');
        $map = [];
        foreach ((array) $api->option('migrated_ids', []) as $from => $to) {
            $map[(int) $from] = (int) $to;
        }
        $users = [];
        try {
            foreach ($api->users() as $user) {
                $users[(string) $user['username']] = (int) $user['id'];
            }
        } catch (Throwable) {
            // No user list: history entries are imported without an author.
        }
        // Posts published before file names were stored keep {slug}.html (what 1.1 did on boot).
        $fileFromSlug = (int) $api->option('post_files', 0) !== 1;

        $pages = $store->pages();
        $moved = 0;
        $errors = [];
        $livePaths = [];
        $items = [];
        foreach ($legacy as $post) {
            $items[] = [$post, false];
        }
        foreach ($trash as $post) {
            $items[] = [$post, true];
        }
        foreach ($items as [$post, $trashed]) {
            $legacyId = (int) ($post['id'] ?? 0);
            if ($legacyId < 1 || isset($map[$legacyId])) {
                continue;
            }
            try {
                if ($fileFromSlug && ($post['status'] ?? '') === 'published' && trim((string) ($post['file'] ?? '')) === '' && (string) ($post['slug'] ?? '') !== '') {
                    $post['file'] = (string) $post['slug'];
                }
                $record = $post;
                $record['id'] = 0;
                $record['legacy_id'] = $legacyId;
                $record['title'] = trim((string) ($post['title'] ?? '')) ?: 'Untitled post';
                if ((string) ($record['body_html'] ?? '') === '' && (string) ($record['body_markdown'] ?? '') !== '') {
                    $record['body_html'] = $api->cleanHtml(CmsMarkdown::toHtml((string) $record['body_markdown']));
                }
                $file = trim((string) ($record['file'] ?? ''));
                $saved = $pages->save($record, null);
                $id = (int) $saved['id'];
                // History first, so the page's own later entries come after it.
                foreach (array_reverse($store->revisions($legacyId)) as $rev) {
                    $at = CmsPublish::timestamp($rev['saved_at'] ?? null) ?? time();
                    $user = $users[(string) ($rev['saved_by'] ?? '')] ?? null;
                    $api->importCheckpoint($id, CmsPosts::snapshot($rev, $bodyTypeId, $templateId), gmdate('Y-m-d H:i:s', $at), $user);
                }
                if ($file !== '') {
                    // The post has been live at posts/{file}.html, so that address is fixed.
                    $api->updatePage($id, ['kind' => CmsPosts::KIND, 'slug_locked' => true]);
                    if (!$trashed && ($post['status'] ?? '') === 'published' && !CmsPublish::isScheduled($post)) {
                        $livePaths[] = 'posts/' . $file . '.html';
                    }
                }
                if ($trashed) {
                    $pages->trashPost($id, (string) ($post['trashed_at'] ?? date('Y-m-d H:i:s')));
                }
                $map[$legacyId] = $id;
                $api->setOption('migrated_ids', $map);
                $moved++;
            } catch (Throwable $e) {
                $errors[] = 'Post ' . $legacyId . ' (' . (string) ($post['title'] ?? '') . '): ' . $e->getMessage();
            }
        }

        // Sneeze publishes these files from now on, so the CMS must not turn them into redirects.
        $written = array_values(array_diff(array_map('strval', (array) $api->option('written_paths', [])), $livePaths));
        $api->setOption('written_paths', $written);

        if ($errors !== []) {
            $api->setOption('migration_errors', $errors);
            $api->audit('migration_incomplete', count($errors) . ' posts', [
                'label' => 'Moved ' . $moved . ' posts to pages; ' . count($errors) . ' could not be moved and stay in the old store',
                'errors' => array_slice($errors, 0, 10),
            ]);
            return $moved;
        }

        $api->setOption('legacy_posts', ['posts' => $legacy, 'trash' => $trash, 'migrated_at' => date('Y-m-d H:i:s')]);
        foreach ($items as [$post]) {
            $store->dropRevisions((int) ($post['id'] ?? 0));
        }
        $api->setOption('posts', null);
        $api->setOption('trash', null);
        $api->setOption('migration_errors', null);
        $api->setOption('posts_version', self::DONE);
        if ($moved > 0) {
            $api->audit('migrated', $moved . ' posts', [
                'label' => 'Moved ' . $moved . ' ' . ($moved === 1 ? 'post' : 'posts') . ' into Sneeze pages, with their revisions as page history',
                'posts' => $moved,
            ]);
        }
        return $moved;
    }
}
