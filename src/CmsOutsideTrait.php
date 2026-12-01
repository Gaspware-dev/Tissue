<?php

declare(strict_types=1);

/**
 * The plugin's links to the outside world, kept apart from Plugin.php: visitor comments filed
 * from Sneeze's form intake, webmentions fetched from webmention.io, announcing a post on
 * Mastodon and Bluesky, a Buttondown draft, Plausible numbers, social images and the podcast
 * feed. Every call out goes through PluginApi::http() and only to hosts plugin.json lists or the
 * admin typed into a setting.
 *
 * Used by CmsPlugin, which owns $warnings and the other helpers this trait calls.
 */
trait CmsOutsideFeatures
{
    private function registerOutside(PluginApi $api): void
    {
        try {
            $api->schema('comments', [
                'post_id' => 'int index',
                'name' => 'text',
                'body' => 'text',
                'status' => 'text index default pending',
            ]);
            $api->schema('mentions', [
                'wm_id' => 'int unique',
                'target' => 'text index',
                'source' => 'text',
                'author' => 'text',
                'kind' => 'text',
                'body' => 'text',
                'published' => 'text',
            ]);
        } catch (Throwable) {
            // No data store on this Sneeze: comments and mentions stay off.
            return;
        }

        // A comment arrives as a Form block submission from the post page. It is filed as
        // pending, taken out of the Forms list, and shown after someone approves it.
        $api->on('forms.submitted', function (array $context) use ($api): void {
            if (($context['form_id'] ?? '') !== 'cms-comment') {
                return;
            }
            $fields = is_array($context['fields'] ?? null) ? $context['fields'] : [];
            $postId = (int) ($fields['post'] ?? 0);
            $body = trim((string) ($fields['comment'] ?? ''));
            $name = trim((string) ($fields['name'] ?? ''));
            $post = $postId > 0 ? (new CmsStore($api))->pages()->find($postId) : null;
            if ($post === null || $body === '' || $post['status'] !== 'published' || empty($this->design($api)['post_comments'])) {
                return;
            }
            $api->table('comments')->insert([
                'post_id' => $postId,
                'name' => mb_substr($name !== '' ? $name : 'Anonymous', 0, 80),
                'body' => mb_substr($body, 0, 2000),
                'status' => 'pending',
            ]);
            try {
                $api->deleteFormSubmission((int) ($context['submission_id'] ?? 0));
                $api->notify('New comment to approve', ['body' => 'On “' . $post['title'] . '”', 'link' => 'workspace/cms', 'audience' => 'admins', 'dedupe_key' => 'cms-comment-' . $postId]);
            } catch (Throwable) {
                // The comment is saved either way.
            }
        });

        $api->route('GET', 'comments', function (array $body, array $query) use ($api): array {
            unset($body);
            $status = (string) ($query['status'] ?? 'pending');
            $rows = $api->table('comments')->where(['status' => in_array($status, ['pending', 'approved', 'spam'], true) ? $status : 'pending'])->orderBy('id', 'desc')->limit(200)->get();
            $titles = [];
            foreach ((new CmsStore($api))->posts() as $post) {
                $titles[(int) $post['id']] = (string) $post['title'];
            }
            return ['comments' => array_map(static fn(array $r): array => [
                'id' => (int) $r['id'], 'post_id' => (int) $r['post_id'], 'post' => $titles[(int) $r['post_id']] ?? '(deleted post)',
                'name' => (string) $r['name'], 'body' => (string) $r['body'], 'status' => (string) $r['status'], 'created_at' => (string) $r['created_at'],
            ], $rows)];
        }, ['admin' => true]);

        $api->route('POST', 'comments/moderate', function (array $body) use ($api): array {
            $id = (int) ($body['id'] ?? 0);
            $action = (string) ($body['action'] ?? '');
            $row = $api->table('comments')->find($id);
            if ($row === null || !in_array($action, ['approve', 'spam', 'delete'], true)) {
                return $this->fail('Comment not found');
            }
            $wasShown = $row['status'] === 'approved';
            if ($action === 'delete') {
                $api->table('comments')->where(['id' => $id])->delete();
            } else {
                $api->table('comments')->where(['id' => $id])->update(['status' => $action === 'approve' ? 'approved' : 'spam']);
            }
            $shown = $action === 'approve';
            if ($wasShown !== $shown) {
                $this->rebuildPostPages($api, [(int) $row['post_id']]);
            }
            $api->audit('comment_' . $action, (string) $id, ['label' => ucfirst($action === 'approve' ? 'Approved' : ($action === 'spam' ? 'Marked as spam' : 'Deleted')) . ' a comment from ' . $row['name'], 'post_id' => (int) $row['post_id']]);
            return ['ok' => true];
        }, ['admin' => true]);

        $api->route('POST', 'mentions/refresh', function () use ($api): array {
            return $this->refreshMentions($api, true);
        }, ['admin' => true]);

        $api->route('POST', 'posts/announce', function (array $body) use ($api): array {
            return $this->announce($api, (int) ($body['id'] ?? 0), (array) ($body['services'] ?? []), !empty($body['again']));
        });

        $api->route('POST', 'posts/newsletter', function (array $body) use ($api): array {
            return $this->newsletterDraft($api, (int) ($body['id'] ?? 0));
        });

        $api->route('POST', 'posts/og-image', function (array $body) use ($api): array {
            return $this->makeSocialImage($api, (int) ($body['id'] ?? 0));
        });

        $api->route('GET', 'stats', function (array $body, array $query) use ($api): array {
            unset($body);
            return $this->plausibleStats($api, !empty($query['fresh']));
        });

        $api->on('scheduler.run', function () use ($api): void {
            // At most once an hour, and only when a webmention.io token is set.
            $last = strtotime((string) $api->option('mentions_checked_at', '')) ?: 0;
            if ($last < time() - 3600 && trim((string) $api->option('webmention_token', '')) !== '') {
                $this->refreshMentions($api, false);
            }
        });
    }

    /** @param list<int> $ids */
    private function rebuildPostPages(PluginApi $api, array $ids): void
    {
        $this->resetCaches();
        $live = [];
        foreach ($ids as $id) {
            $post = (new CmsStore($api))->pages()->find($id);
            if ($post !== null && $post['page_status'] === 'published' && $post['status'] === 'published') {
                $live[] = $id;
            }
        }
        if ($live === []) {
            return;
        }
        $this->syncing = true;
        try {
            $api->rebuildPages(['ids' => $live]);
        } catch (Throwable $e) {
            $this->warnings[] = 'Posts were not republished: ' . $e->getMessage();
        } finally {
            $this->syncing = false;
            $this->resetCaches();
        }
    }

    // ------------------------------------------------------------------ what a post page shows

    /**
     * Share buttons, newsletter sign-up, mentions and comments for the end of a post body.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $options
     */
    private function outsideHtml(PluginApi $api, array $post, array $options): string
    {
        if (empty($post['file']) && empty($post['share_token'])) {
            return '';
        }
        $url = $api->publicPath(CmsPublish::postPath($post));
        $out = '';
        if (!empty($options['post_share'])) {
            $services = array_values(array_filter(array_map('trim', explode(',', (string) $options['share_services']))));
            $out .= CmsOutside::shareButtons($url, (string) $post['title'], $services, (string) $options['share_label'], $this->hostSetting($api, 'mastodon_instance'));
        }
        if (!empty($options['post_newsletter'])) {
            $out .= CmsOutside::newsletterForm((string) $api->option('buttondown_username', ''), (string) $options['newsletter_heading']);
        }
        if (!empty($options['post_mentions'])) {
            $out .= CmsOutside::mentions($this->mentionsFor($api, $url), (string) $options['mentions_heading']);
        }
        if (!empty($options['post_comments'])) {
            $out .= CmsOutside::comments($this->commentsFor($api, (int) $post['id']), $api->studioUrl('api/forms/submit'), (string) $post['id'], ['heading' => (string) $options['comments_heading']]);
        }
        return $out === '' ? '' : '<style>' . CmsOutside::css() . '</style>' . $out;
    }

    /** @return list<array{name: string, text: string, at: string}> */
    private function commentsFor(PluginApi $api, int $postId): array
    {
        try {
            $rows = $api->table('comments')->where(['post_id' => $postId, 'status' => 'approved'])->orderBy('id', 'asc')->limit(500)->get();
        } catch (Throwable) {
            return [];
        }
        return array_map(static fn(array $r): array => ['name' => (string) $r['name'], 'text' => (string) $r['body'], 'at' => (string) $r['created_at']], $rows);
    }

    /** @return list<array{author: string, url: string, type: string, text: string, at: string}> */
    private function mentionsFor(PluginApi $api, string $postUrl): array
    {
        $path = rtrim((string) parse_url($postUrl, PHP_URL_PATH), '/');
        try {
            $rows = $api->table('mentions')->orderBy('id', 'asc')->limit(1000)->get();
        } catch (Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            if (rtrim((string) parse_url((string) $row['target'], PHP_URL_PATH), '/') !== $path) {
                continue;
            }
            $out[] = ['author' => (string) $row['author'], 'url' => (string) $row['source'], 'type' => (string) $row['kind'], 'text' => (string) $row['body'], 'at' => (string) $row['published']];
        }
        return $out;
    }

    /** A setting that holds a host name, or ''. */
    private function hostSetting(PluginApi $api, string $key): string
    {
        $value = trim((string) $api->option($key, ''));
        $value = preg_replace('#^https?://#i', '', $value) ?? '';
        $value = rtrim($value, '/');
        return preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $value) === 1 ? strtolower($value) : '';
    }

    /**
     * Tags every page gets: the Plausible script, the webmention endpoint, the podcast link.
     *
     * @param list<mixed> $tags
     * @return list<mixed>
     */
    private function outsideHeadTags(PluginApi $api, array $tags): array
    {
        $options = $this->design($api);
        $site = (string) parse_url($api->publicPath('/'), PHP_URL_HOST);
        if (!empty($options['plausible'])) {
            $domain = trim((string) $api->option('plausible_site', '')) ?: $site;
            $script = CmsOutside::plausibleScript($this->hostSetting($api, 'plausible_host') ?: 'plausible.io', $domain);
            if ($script !== '') {
                $tags[] = $script;
            }
        }
        if (!empty($options['post_mentions']) && trim((string) $api->option('webmention_token', '')) !== '' && $site !== '') {
            $tags[] = '<link rel="webmention" href="https://webmention.io/' . htmlspecialchars($site, ENT_QUOTES) . '/webmention">';
        }
        if (in_array('podcast.xml', $this->writtenPaths($api), true)) {
            $tags[] = '<link rel="alternate" type="application/rss+xml" title="' . htmlspecialchars((string) $options['podcast_title'] ?: $api->site()['title'] . ' podcast', ENT_QUOTES) . '" href="' . htmlspecialchars($api->publicPath('podcast.xml'), ENT_QUOTES) . '">';
        }
        return $tags;
    }

    // ------------------------------------------------------------------ webmentions

    /** @return array<string, mixed> */
    private function refreshMentions(PluginApi $api, bool $manual): array
    {
        $token = trim((string) $api->option('webmention_token', ''));
        $domain = (string) parse_url($api->publicPath('/'), PHP_URL_HOST);
        if ($token === '' || $domain === '') {
            return $manual ? $this->fail('Add your webmention.io token under Plugins, CMS settings first') : ['added' => 0];
        }
        $api->setOption('mentions_checked_at', date('Y-m-d H:i:s'));
        try {
            $response = $api->http('GET', 'https://webmention.io/api/mentions.jf2?' . http_build_query(['domain' => $domain, 'token' => $token, 'per-page' => 200]), ['timeout' => 15]);
        } catch (Throwable $e) {
            return $manual ? $this->fail('webmention.io did not answer: ' . $e->getMessage()) : ['added' => 0];
        }
        $children = is_array($response['json']['children'] ?? null) ? $response['json']['children'] : [];
        if ($response['status'] >= 400 || (!$children && !is_array($response['json'] ?? null))) {
            return $manual ? $this->fail('webmention.io answered ' . $response['status']) : ['added' => 0];
        }
        $table = $api->table('mentions');
        $added = 0;
        $targets = [];
        foreach ($children as $child) {
            if (!is_array($child) || (int) ($child['wm-id'] ?? 0) < 1 || !preg_match('#^https?://#', (string) ($child['url'] ?? ''))) {
                continue;
            }
            $existed = $table->where(['wm_id' => (int) $child['wm-id']])->first() !== null;
            $table->upsert([
                'wm_id' => (int) $child['wm-id'],
                'target' => (string) ($child['wm-target'] ?? ''),
                'source' => (string) $child['url'],
                'author' => mb_substr((string) ($child['author']['name'] ?? ''), 0, 120),
                'kind' => (string) ($child['wm-property'] ?? 'mention-of'),
                'body' => mb_substr((string) ($child['content']['text'] ?? ''), 0, 500),
                'published' => (string) ($child['published'] ?? $child['wm-received'] ?? ''),
            ], 'wm_id');
            if (!$existed) {
                $added++;
                $targets[(string) parse_url((string) ($child['wm-target'] ?? ''), PHP_URL_PATH)] = true;
            }
        }
        if ($added > 0) {
            $ids = [];
            foreach ((new CmsStore($api))->posts() as $post) {
                if (!empty($post['file']) && isset($targets[(string) parse_url($api->publicPath(CmsPublish::postPath($post)), PHP_URL_PATH)])) {
                    $ids[] = (int) $post['id'];
                }
            }
            $this->rebuildPostPages($api, $ids);
        }
        return ['added' => $added, 'total' => $table->count()];
    }

    // ------------------------------------------------------------------ announcing a post

    /**
     * Post a link to Mastodon and/or Bluesky. Only when asked, and a second time only when
     * the editor confirms ("again").
     *
     * @param list<mixed> $services
     * @return array<string, mixed>
     */
    private function announce(PluginApi $api, int $id, array $services, bool $again): array
    {
        $post = $id > 0 ? (new CmsStore($api))->pages()->find($id) : null;
        if ($post === null || $post['status'] !== 'published' || CmsPublish::isScheduled($post) || empty($post['file'])) {
            return $this->fail('Publish the post first');
        }
        $services = array_values(array_intersect(array_map('strval', $services), ['mastodon', 'bluesky']));
        if ($services === []) {
            return $this->fail('Choose Mastodon or Bluesky');
        }
        $done = (array) ($api->pageMeta($id)['announced'] ?? []);
        $done = is_array($done) ? $done : [];
        $url = $api->publicPath(CmsPublish::postPath($post));
        $title = (string) $post['title'];
        $results = [];
        foreach ($services as $service) {
            if (isset($done[$service]) && !$again) {
                $results[$service] = ['ok' => false, 'error' => 'Already announced on ' . $done[$service] . '. Confirm to post again.'];
                continue;
            }
            try {
                $results[$service] = $service === 'mastodon' ? $this->postMastodon($api, $post, $title, $url) : $this->postBluesky($api, $title, $url);
            } catch (Throwable $e) {
                $results[$service] = ['ok' => false, 'error' => $e->getMessage()];
            }
            if (!empty($results[$service]['ok'])) {
                $done[$service] = date('Y-m-d H:i');
            }
        }
        $api->setPageMeta($id, 'announced', $done === [] ? null : $done);
        $api->audit('post_announced', $title, ['label' => 'Announced “' . $title . '” on ' . implode(' and ', array_keys(array_filter($results, static fn(array $r): bool => !empty($r['ok'])))) ?: 'no service', 'post_id' => $id]);
        return ['results' => $results, 'announced' => $done];
    }

    /** @return array{ok: bool, url?: string, error?: string} */
    private function postMastodon(PluginApi $api, array $post, string $title, string $url): array
    {
        $host = $this->hostSetting($api, 'mastodon_instance');
        $token = trim((string) $api->option('mastodon_token', ''));
        if ($host === '' || $token === '') {
            return ['ok' => false, 'error' => 'Set the Mastodon instance and access token under Plugins, CMS settings'];
        }
        $response = $api->http('POST', 'https://' . $host . '/api/v1/statuses', [
            'headers' => ['Authorization' => 'Bearer ' . $token, 'Idempotency-Key' => 'cms-' . $post['id'] . '-' . substr(md5($url), 0, 8)],
            'json' => ['status' => CmsOutside::statusText($title, $url, (array) $post['tags']), 'visibility' => 'public'],
            'timeout' => 20,
        ]);
        if ($response['status'] >= 400) {
            return ['ok' => false, 'error' => 'Mastodon answered ' . $response['status'] . ': ' . (string) ($response['json']['error'] ?? '')];
        }
        return ['ok' => true, 'url' => (string) ($response['json']['url'] ?? '')];
    }

    /** @return array{ok: bool, url?: string, error?: string} */
    private function postBluesky(PluginApi $api, string $title, string $url): array
    {
        $host = $this->hostSetting($api, 'bluesky_pds');
        $handle = trim((string) $api->option('bluesky_handle', ''));
        $password = trim((string) $api->option('bluesky_password', ''));
        if ($host === '' || $handle === '' || $password === '') {
            return ['ok' => false, 'error' => 'Set the Bluesky server, handle and app password under Plugins, CMS settings'];
        }
        $session = $api->http('POST', 'https://' . $host . '/xrpc/com.atproto.server.createSession', ['json' => ['identifier' => $handle, 'password' => $password], 'timeout' => 20]);
        if ($session['status'] >= 400 || empty($session['json']['accessJwt'])) {
            return ['ok' => false, 'error' => 'Bluesky sign-in failed (' . $session['status'] . ')'];
        }
        $record = CmsOutside::blueskyRecord($title, $url) + ['$type' => 'app.bsky.feed.post', 'createdAt' => gmdate('Y-m-d\TH:i:s.000\Z')];
        $created = $api->http('POST', 'https://' . $host . '/xrpc/com.atproto.repo.createRecord', [
            'headers' => ['Authorization' => 'Bearer ' . $session['json']['accessJwt']],
            'json' => ['repo' => $session['json']['did'], 'collection' => 'app.bsky.feed.post', 'record' => $record],
            'timeout' => 20,
        ]);
        if ($created['status'] >= 400) {
            return ['ok' => false, 'error' => 'Bluesky answered ' . $created['status']];
        }
        return ['ok' => true, 'url' => (string) ($created['json']['uri'] ?? '')];
    }

    // ------------------------------------------------------------------ newsletter

    /** A draft email at Buttondown with the post's summary and link. Nothing is sent. */
    private function newsletterDraft(PluginApi $api, int $id): array
    {
        $post = $id > 0 ? (new CmsStore($api))->pages()->find($id) : null;
        $key = trim((string) $api->option('buttondown_key', ''));
        if ($post === null || empty($post['file'])) {
            return $this->fail('Publish the post first');
        }
        if ($key === '') {
            return $this->fail('Add your Buttondown API key under Plugins, CMS settings');
        }
        $url = $api->publicPath(CmsPublish::postPath($post));
        $excerpt = trim((string) $post['excerpt']) ?: CmsContent::analyze((string) $post['body_html'])['words'] . ' words';
        $body = $excerpt . "\n\n[Read the post](" . $url . ")\n";
        try {
            $response = $api->http('POST', 'https://api.buttondown.email/v1/emails', [
                'headers' => ['Authorization' => 'Token ' . $key],
                'json' => ['subject' => (string) $post['title'], 'body' => $body, 'status' => 'draft'],
                'timeout' => 20,
            ]);
        } catch (Throwable $e) {
            return $this->fail('Buttondown did not answer: ' . $e->getMessage());
        }
        if ($response['status'] >= 400) {
            return $this->fail('Buttondown answered ' . $response['status']);
        }
        $api->audit('newsletter_draft', (string) $post['title'], ['label' => 'Made a Buttondown draft for “' . $post['title'] . '”', 'post_id' => $id]);
        return ['ok' => true];
    }

    // ------------------------------------------------------------------ social image

    /** A 1200x630 card with the title, stored in the media library and set as the social image. */
    private function makeSocialImage(PluginApi $api, int $id): array
    {
        $store = new CmsStore($api);
        $post = $id > 0 ? $store->pages()->find($id) : null;
        if ($post === null) {
            return $this->fail('Post not found');
        }
        $font = 'assets/fonts/DejaVuSans-Bold.ttf';
        $site = (string) ($api->site()['title'] ?? '');
        try {
            $png = $api->renderImage([
                'w' => 1200, 'h' => 630, 'background' => '#111827',
                'layers' => [
                    ['rect' => [0, 0, 24, 630], 'color' => '#3b82f6'],
                    ['text' => (string) $post['title'], 'font' => $font, 'size' => 72, 'color' => '#ffffff', 'box' => [80, 80, 1040, 400], 'valign' => 'middle', 'line_height' => 1.2, 'max_lines' => 4, 'shrink' => true],
                    ['text' => $site, 'font' => $font, 'size' => 32, 'color' => '#9ca3af', 'box' => [80, 520, 1040, 60], 'valign' => 'bottom'],
                ],
            ]);
            $media = $api->importMediaBytes('social-' . CmsStore::slugify((string) $post['slug'], (string) $post['title']) . '.png', $png, ['alt' => (string) $post['title']]);
        } catch (Throwable $e) {
            return $this->fail('Could not draw the image: ' . $e->getMessage());
        }
        $path = (string) ($media['path'] ?? '');
        if ($path === '') {
            return $this->fail('The image was not stored');
        }
        $api->updatePage($id, ['og_image' => $path]);
        $this->resetCaches();
        return ['post' => $this->forEditor($api, $store->pages()->find($id) ?? $post), 'path' => $path];
    }

    // ------------------------------------------------------------------ Plausible

    /** @return array<string, mixed> */
    private function plausibleStats(PluginApi $api, bool $fresh): array
    {
        $key = trim((string) $api->option('plausible_key', ''));
        $site = trim((string) $api->option('plausible_site', '')) ?: (string) parse_url($api->publicPath('/'), PHP_URL_HOST);
        if ($key === '' || $site === '') {
            return ['configured' => false, 'pages' => []];
        }
        $cache = (array) $api->option('stats_cache', []);
        if (!$fresh && ($cache['at'] ?? 0) > time() - 1800 && isset($cache['pages'])) {
            return ['configured' => true, 'pages' => $cache['pages'], 'cached' => true];
        }
        $host = $this->hostSetting($api, 'plausible_host') ?: 'plausible.io';
        try {
            $response = $api->http('GET', 'https://' . $host . '/api/v1/stats/breakdown?' . http_build_query([
                'site_id' => $site, 'period' => '30d', 'property' => 'event:page', 'metrics' => 'visitors,pageviews', 'limit' => 200,
            ]), ['headers' => ['Authorization' => 'Bearer ' . $key], 'timeout' => 15]);
        } catch (Throwable $e) {
            return ['configured' => true, 'pages' => (array) ($cache['pages'] ?? []), 'error' => $e->getMessage()];
        }
        if ($response['status'] >= 400) {
            return ['configured' => true, 'pages' => (array) ($cache['pages'] ?? []), 'error' => 'Plausible answered ' . $response['status']];
        }
        $byPath = [];
        foreach ((array) ($response['json']['results'] ?? []) as $row) {
            $byPath[rtrim((string) ($row['page'] ?? ''), '/')] = ['visitors' => (int) ($row['visitors'] ?? 0), 'pageviews' => (int) ($row['pageviews'] ?? 0)];
        }
        $pages = [];
        foreach ((new CmsStore($api))->posts() as $post) {
            if (empty($post['file']) || $post['status'] !== 'published') {
                continue;
            }
            $path = rtrim((string) parse_url($api->publicPath(CmsPublish::postPath($post)), PHP_URL_PATH), '/');
            $stat = $byPath[$path] ?? ($byPath[preg_replace('/\.html$/', '', $path)] ?? null);
            $pages[] = ['id' => (int) $post['id'], 'title' => (string) $post['title'], 'visitors' => $stat['visitors'] ?? 0, 'pageviews' => $stat['pageviews'] ?? 0];
        }
        usort($pages, static fn(array $a, array $b): int => $b['pageviews'] <=> $a['pageviews']);
        $pages = array_slice($pages, 0, 20);
        $api->setOption('stats_cache', ['at' => time(), 'pages' => $pages]);
        return ['configured' => true, 'pages' => $pages];
    }

    // ------------------------------------------------------------------ podcast

    /** podcast.xml, or null when the podcast is off or has no episodes. */
    private function podcastXml(PluginApi $api, array $posts): ?string
    {
        $options = $this->design($api);
        if (empty($options['podcast_enabled'])) {
            return null;
        }
        $site = $api->site();
        $episodes = [];
        foreach ($posts as $post) {
            $audio = trim((string) ($post['audio_url'] ?? ''));
            if ($audio === '' || ($post['source'] ?? 'cms') === 'file') {
                continue;
            }
            $media = $api->mediaByPath($audio);
            $episodes[] = [
                'title' => (string) $post['title'],
                'link' => $api->publicPath(CmsPublish::postPath($post)),
                'description' => (string) ($post['excerpt'] ?: CmsContent::analyze((string) $post['body_html'])['words'] . ' words'),
                'date' => (string) ($post['published_at'] ?? ''),
                'audio' => preg_match('#^https?://#i', $audio) ? $audio : $api->publicPath($audio),
                'bytes' => (int) ($media['size'] ?? $media['bytes'] ?? 0),
                'duration' => CmsPodcast::duration((string) ($post['audio_duration'] ?? '')),
                'episode' => (int) ($post['episode'] ?? 0),
            ];
        }
        if ($episodes === []) {
            return null;
        }
        $image = trim((string) $options['podcast_image']);
        return CmsPodcast::feed([
            'title' => (string) ($options['podcast_title'] ?: ($site['title'] ?? 'Podcast')),
            'description' => (string) $options['podcast_description'],
            'author' => (string) ($options['podcast_author'] ?: ($site['title'] ?? '')),
            'email' => (string) $options['podcast_email'],
            'image' => $image === '' ? '' : (preg_match('#^https?://#i', $image) ? $image : $api->publicPath($image)),
            'category' => (string) $options['podcast_category'],
            'language' => 'en',
            'link' => $api->publicPath(CmsPublish::INDEX_PATH),
            'url' => $api->publicPath('podcast.xml'),
        ], $episodes);
    }
}
