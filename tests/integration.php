<?php
declare(strict_types=1);

// Boots this plugin inside a real Sneeze checkout and runs a publish end to end.
// Usage: SNEEZE_DIR=/path/to/sneeze php tests/integration.php
$sneeze = rtrim((string) getenv('SNEEZE_DIR'), '/');
$tissue = dirname(__DIR__);
if ($sneeze === '' || !is_file($sneeze . '/lib/PluginApi.php')) {
    fwrite(STDERR, "Set SNEEZE_DIR to a Sneeze checkout (v2.0.0-rc.1 or later).\n");
    exit(2);
}
spl_autoload_register(function (string $c) use ($sneeze): void { $f = "$sneeze/lib/$c.php"; if (is_file($f)) require $f; });
$fail = 0;
function ok(bool $c, string $m): void { global $fail; echo ($c ? 'ok  ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; }

$install = sys_get_temp_dir() . '/tissue-it-' . bin2hex(random_bytes(4));
mkdir("$install/lib", 0755, true);
file_put_contents("$install/VERSION", "2.0.0-rc.1\n");
file_put_contents("$install/index.php", "<?php\n");
Config::init($install);
@mkdir(Config::dataDir(), 0750, true);
file_put_contents(Config::dataDir() . '/config.json', json_encode(['setup_complete' => false]));
Config::init($install);
Database::connect(Config::dataDir());
$site = "$install/site"; mkdir($site);
Config::set('site_root', $site); Config::set('setup_complete', true); Config::save();

// The manifest id must match the directory name, so link this checkout in as plugins/cms.
$pluginDir = "$install/plugins/cms";
mkdir(dirname($pluginDir), 0755, true);
symlink($tissue, $pluginDir);
$manifest = PluginManifest::parse($pluginDir);
$supported = method_exists(PluginApi::class, 'supports') ? PluginApi::supports((int) $manifest['api']) : $manifest['api'] === PluginApi::VERSION;
ok($supported, 'host loads plugin api ' . $manifest['api'] . ' (host speaks ' . PluginApi::VERSION . ')');
require "$tissue/Plugin.php";
$api = PluginApi::forPlugin($manifest, $pluginDir);

// Data from an earlier version: a published post without a stored file name,
// and the old Posts template.
$api->setOption('posts', [[
    'id' => 1, 'title' => 'Old Post', 'slug' => 'old-post', 'status' => 'published',
    'body_markdown' => 'Old', 'body_html' => '<p>Old</p>', 'published_at' => '2023-01-01 08:00:00',
    'updated_at' => '2023-01-01 08:00:00', 'excerpt' => 'From before',
]]);
$api->setOption('trash', [[
    'id' => 9, 'title' => 'Binned', 'slug' => 'binned', 'status' => 'draft', 'body_html' => '<p>Bin</p>',
    'trashed_at' => date('Y-m-d H:i:s'), 'updated_at' => '2023-01-02 08:00:00',
]]);
$api->setOption('rev_1', [
    ['rev' => 2, 'title' => 'Old Post v2', 'body_html' => '<p>v2</p>', 'saved_at' => '2023-01-01 07:00:00', 'saved_by' => ''],
    ['rev' => 1, 'title' => 'Old Post v1', 'body_html' => '<p>v1</p>', 'saved_at' => '2022-12-31 07:00:00', 'saved_by' => ''],
]);
$api->setOption('next_post_id', 10);
$api->saveTemplate(['name' => 'Posts', 'slug' => 'posts', 'html' => CmsPublish::legacyIndexTemplateHtml(), 'css' => '', 'js' => '']);
$api->saveTemplate(['name' => 'My post layout', 'slug' => 'post', 'html' => CmsPublish::postTemplateHtmlV1(), 'css' => CmsPublish::postTemplateCssV1(), 'js' => '']);

(new CmsPlugin())->boot($api);
$c = $api->contributions();
ok(count($c['workspaces']) === 2 && $c['workspaces'][0]['section'] === 'content' && $c['workspaces'][1]['id'] === 'cms-settings' && !empty($c['workspaces'][1]['admin']), 'CMS workspace in content, admin CMS Settings workspace');
ok(count($c['write_panels']) === 1 && count($c['side_tabs']) === 1 && $c['side_tabs'][0]['id'] === 'post', 'binding is a write panel, post settings a side tab');
ok(count($c['page_kinds']) === 1 && $c['page_kinds'][0]['id'] === 'cms.post' && $c['page_kinds'][0]['prefix'] === 'posts/' && $c['page_kinds'][0]['editor']['simple'] === 'workspace:cms#post-{id}', 'posts are a page kind');
ok(count($c['dashboard_panels']) === 1, 'dashboard panel');
$allPosts = fn (): array => [...(new CmsStore($api))->posts()];
$postBy = function (string $key, mixed $value) use ($allPosts): ?array { foreach ($allPosts() as $p) { if (($p[$key] ?? null) === $value) { return $p; } } return null; };
ok(PluginHooks::errors() === [], 'no hook errors after boot');
$old = $postBy('legacy_id', 1);
ok(($old['file'] ?? '') === 'old-post' && $old['page_slug'] === 'posts/old-post' && $old['slug_locked'], 'existing published post moved to a page at its old address');
ok($api->option('posts') === null && (int) $api->option('posts_version') === 3 && is_array($api->option('legacy_posts')), 'old store emptied, backup kept');
ok(PageRepository::get((int) $old['id'], false)['page_kind'] === 'cms.post', 'moved post has the post kind');
ok(!in_array((int) $old['id'], array_map(fn ($p) => (int) $p['id'], $api->pages()), true), 'posts are not in the Pages list');
$cps = PageHistory::checkpoints((int) $old['id']);
ok(count($cps) >= 2 && in_array('2022-12-31 07:00:00', array_column($cps, 'created_at'), true) && $cps[count($cps) - 1]['created_at'] === '2022-12-31 07:00:00', 'old revisions are in the page history, oldest first: ' . json_encode(array_column($cps, 'created_at')));
ok($api->option('rev_1') === null, 'old revision option removed');
$binned = (new CmsStore($api))->trash();
ok(count($binned) === 1 && $binned[0]['title'] === 'Binned' && $binned[0]['legacy_id'] === 9, 'the trash moved as an archived page');
ok($api->pageBody((int) $old['id']) === '<p>Old</p>', 'the body is the page body block');
ok(array_column($api->jobs('pending'), 'name') === ['sync_posts'], 'moved posts are published by a job');
$tpl = null;
foreach ($api->templates() as $t) { if ($t['slug'] === 'posts') { $tpl = $api->template((int) $t['id']); } }
ok($tpl !== null && $tpl['html'] === CmsDesign::indexHtml() && $tpl['js'] === CmsDesign::indexJs(), 'untouched Posts template upgraded');
$postTpl = null;
foreach ($api->templates() as $t) { if ($t['slug'] === 'post') { $postTpl = $t; } }
ok($postTpl !== null && $postTpl['html'] === CmsDesign::postHtml() && $postTpl['name'] === 'My post layout', 'untouched Post template upgraded, name kept');

// Media: one large image (copied to the asset folder) and one small one (inlined).
$big = imagecreatetruecolor(300, 300);
for ($x = 0; $x < 300; $x += 2) { for ($y = 0; $y < 300; $y += 2) { imagesetpixel($big, $x, $y, random_int(0, 0xFFFFFF)); } }
ob_start(); imagepng($big); $bigBytes = (string) ob_get_clean();
$small = imagecreatetruecolor(4, 4);
ob_start(); imagepng($small); $smallBytes = (string) ob_get_clean();
$bigMedia = $api->importMediaBytes('big.png', $bigBytes);
$smallMedia = $api->importMediaBytes('small.png', $smallBytes);
ok(strlen($bigBytes) > 8192 && strlen($smallBytes) < 8192, 'test images straddle the inline limit');

$routes = (new ReflectionClass(Plugins::class))->getStaticPropertyValue('routes');
$call = fn (string $m, string $p, array $body = [], array $q = []) => ($routes["$m cms $p"]['handler'])($body, $q, []);
$r = $call('POST', 'posts', ['title' => 'Hello World', 'status' => 'published', 'body_markdown' => '# Hi', 'published_at' => '2024-03-01 10:00:00', 'featured_image' => (string) $bigMedia['path'], 'tags' => 'launch']);
ok(($r['post']['file'] ?? '') === 'hello-world-2024-03-01-1000', 'new post file is title-datetime: ' . ($r['post']['file'] ?? ''));
$helloId = (int) $r['post']['id'];
$r = $call('POST', 'posts', ['title' => 'Second Post', 'status' => 'published', 'body_markdown' => 'Two', 'published_at' => '2024-04-02 14:05:00', 'featured_image' => (string) $smallMedia['path']]);
ok(($r['post']['file'] ?? '') === 'second-post-2024-04-02-1405', 'second post file');
$auto = $call('POST', 'posts', ['title' => 'Auto fields', 'status' => 'draft', 'body_html' => '<p>' . str_repeat('word ', 60) . '</p><img src="uploads/pic.jpg" alt="">']);
$autoPost = $auto['post'] ?? $auto;
ok(mb_strlen((string) ($autoPost['excerpt'] ?? '')) > 80 && mb_strlen((string) $autoPost['excerpt']) <= 161 && str_ends_with((string) $autoPost['excerpt'], '…'), 'empty excerpt is made from the text');
ok(($autoPost['featured_image'] ?? '') !== '' && str_contains((string) $autoPost['featured_image'], 'pic.jpg') && ($autoPost['seo_description'] ?? '') === ($autoPost['excerpt'] ?? 'x') && ($autoPost['og_image'] ?? '') === ($autoPost['featured_image'] ?? 'x'), 'empty featured image, meta description and social image follow the post');
$call('DELETE', 'posts', [], ['id' => (string) ($autoPost['id'] ?? 0)]);
$call('DELETE', 'posts/trash', [], ['id' => (string) ($autoPost['id'] ?? 0)]);
$r = $call('POST', 'posts', ['title' => 'Draft one', 'status' => 'draft']);
ok(($r['post']['file'] ?? null) === null, 'drafts get no file name');
$r = $call('POST', 'posts', ['id' => $helloId, 'title' => 'Hello Renamed', 'status' => 'published', 'body_markdown' => '# Hi', 'published_at' => '2024-03-01 10:00:00', 'featured_image' => (string) $bigMedia['path'], 'tags' => 'launch']);
ok(($r['post']['file'] ?? '') === 'hello-world-2024-03-01-1000', 'renaming a post keeps its file');

// Host publish-all fires sitemap.urls then publish.finished
(new Publisher())->publishAll(null);
ok(PluginHooks::errors() === [], 'no hook errors after publish all: ' . json_encode(PluginHooks::errors()));
ok(is_file("$site/posts/hello-world-2024-03-01-1000.html"), 'post file written');
ok(is_file("$site/posts/old-post.html"), 'old post keeps its URL');
ok(count(glob("$site/posts/draft-one*") ?: []) === 0, 'draft not written');
ok(is_file("$site/posts.html") && is_file("$site/posts/index.json") && is_file("$site/feed.xml"), 'posts.html, index.json, and feed written');
ok(str_contains((string) file_get_contents("$site/posts/index.html"), 'url=/posts.html'), 'old posts/index.html redirects');
$json = json_decode((string) file_get_contents("$site/posts/index.json"), true);
ok(array_column($json['posts'], 'href') === ['/posts/second-post-2024-04-02-1405.html', '/posts/hello-world-2024-03-01-1000.html', '/posts/old-post.html'], 'json lists posts newest first');
ok(str_starts_with((string) $json['posts'][1]['image'], '/uploads/') && is_file($site . $json['posts'][1]['image']), 'large image published and linked from json');
ok(str_starts_with((string) $json['posts'][0]['image'], 'data:image/png'), 'small image inlined in json');
ok($json['posts'][1]['tags'] === ['launch'], 'json carries tags');
$listing = (string) file_get_contents("$site/posts.html");
ok(str_contains($listing, 'data-cms-posts="/posts/index.json"'), 'posts.html points at the json');
ok(str_contains($listing, 'Hello Renamed') && str_contains($listing, 'Old Post'), 'posts.html is rendered with the list');
ok(!str_contains($listing, 'Draft one'), 'posts.html excludes drafts');
$sm = (string) file_get_contents("$site/sitemap.xml");
ok(str_contains($sm, '/posts/hello-world-2024-03-01-1000.html') && str_contains($sm, '/posts.html'), 'host sitemap includes posts and posts.html');
ok(!str_contains($sm, 'posts/index.html'), 'sitemap drops the old index');
preg_match_all("#<loc>([^<]+)</loc>#", $sm, $locs); ok(substr_count($sm, "<url>") === count(PageRepository::active()) + 1, "sitemap = active pages (posts included) + posts.html + 1 tag page: " . implode(" ", $locs[1]));
ok(str_contains($sm, '/posts/tag/launch.html'), 'sitemap lists the tag page');

// Nothing published may depend on the studio, so deleting sneeze/ keeps the site working.
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site, FilesystemIterator::SKIP_DOTS));
$leaks = [];
foreach ($it as $file) {
    if (!preg_match('/\.(html|json|xml)$/', (string) $file)) continue;
    // Sneeze core's speculation rules only exclude /sneeze/ from prefetching; they depend on nothing.
    $text = (string) preg_replace('#<script type="speculationrules">.*?</script>#s', '', (string) file_get_contents((string) $file));
    if (str_contains($text, '/sneeze/') || str_contains($text, 'api/media') || str_contains($text, 'plugin-assets') || str_contains($text, 'api/plugin')) {
        $leaks[] = substr((string) $file, strlen($site));
    }
}
ok($leaks === [], 'no published file references the studio: ' . implode(', ', $leaks));
$draftPost = $postBy('title', 'Draft one');
ok($draftPost !== null && $draftPost['page_status'] === 'draft' && !is_file($site . '/' . $draftPost['page_slug'] . '.html'), 'Publish all leaves draft posts as drafts');
$counts = PluginHooks::filter('dashboard.counts', ['pages' => 1], ['user_id' => 1, 'role' => 'admin']);
ok(($counts['cms_posts']['label'] ?? '') === 'Posts' && $counts['cms_posts']['value'] === 3 && str_contains($counts['cms_posts']['hint'], '1 draft'), 'dashboard tile counts posts: ' . json_encode($counts['cms_posts'] ?? null));
// Pro mode: someone publishes a draft post from the canvas.
$canvas = $call('POST', 'posts', ['title' => 'Canvas post', 'status' => 'draft', 'body_html' => '<p>From the canvas</p>']);
$canvasId = (int) $canvas['post']['id'];
(new Publisher())->publishPage($canvasId, null);
CmsStore::forgetPages();
$canvasPost = $postBy('id', $canvasId);
ok($canvasPost['status'] === 'published' && str_starts_with((string) $canvasPost['file'], 'canvas-post-' . date('Y-m-d')) && is_file("$site/posts/{$canvasPost['file']}.html"), 'a draft published in the canvas goes live under its file name');
ok(!is_file($site . '/posts/draft-canvas-post.html') && str_contains((string) file_get_contents("$site/posts.html"), 'Canvas post'), 'its draft address is not kept and posts.html lists it');
$call('DELETE', 'posts', [], ['id' => (string) $canvasId]);
$call('DELETE', 'posts/trash', [], ['id' => (string) $canvasId]);

// Writing features: anchors, contents, callouts, footnotes, link posts, checks, duplicate, calendar, snippets
$rich = $call('POST', 'posts', ['title' => 'Rich post', 'status' => 'published', 'post_type' => 'link', 'link_url' => 'https://example.org/read', 'published_at' => '2024-05-01 08:00:00',
    'body_html' => '<h2>Alpha part</h2><p>Text[^1] here.</p><h2>Beta part</h2><p>[!warning] Careful.</p><h3>Gamma part</h3><p>[^1]: The note.</p>']);
$richId = (int) $rich['post']['id'];
ok($rich['post']['post_type'] === 'link' && $rich['post']['link_url'] === 'https://example.org/read', 'link post keeps its type and address');
$call('POST', 'posts/publish');
$richFile = (string) $postBy('id', $richId)['file'];
$richHtml = (string) preg_replace('#<script type="speculationrules">.*?</script>#s', '', (string) @file_get_contents("$site/posts/$richFile.html"));
ok(str_contains($richHtml, 'id="alpha-part"') && str_contains($richHtml, 'cms-anchor') && str_contains($richHtml, 'cms-callout-warning') && str_contains($richHtml, 'href="#fn-1"'), 'published post has anchors, a callout and a footnote');
ok(!str_contains($richHtml, 'class="cms-toc"'), 'no table of contents while the option is off');
$call('POST', 'design/options', ['options' => ['post_toc' => 'auto', 'post_progress' => true]]);
$call('POST', 'posts/publish');
$richHtml = (string) preg_replace('#<script type="speculationrules">.*?</script>#s', '', (string) @file_get_contents("$site/posts/$richFile.html"));
ok(str_contains($richHtml, 'class="cms-toc"') && str_contains($richHtml, 'href="#beta-part"') && str_contains($richHtml, 'cms-progress-bar'), 'table of contents and progress bar when the options are on');
ok(!preg_match('#sneeze/|plugin-assets|api/plugin#', $richHtml), 'rich post file does not reference the studio');
$api->setOption('design', null);
$check = $call('POST', 'posts/check', ['title' => 'Rich post', 'body_html' => '<p>Short <img src="/a.jpg"></p>']);
ok($check['words'] === 1 && count($check['missing_alt']) === 1 && $check['seo']['total'] === 8, 'check route reports words, alt text and the SEO checklist');
$dup = $call('POST', 'posts/duplicate', ['id' => $richId]);
$dupId = (int) $dup['post']['id'];
ok($dupId !== $richId && $dup['post']['status'] === 'draft' && $dup['post']['title'] === 'Copy of Rich post' && empty($dup['post']['file']) && $dup['post']['link_url'] === 'https://example.org/read', 'duplicate makes an unpublished copy');
$moved = $call('POST', 'posts/reschedule', ['id' => $dupId, 'date' => '2031-02-03']);
ok(str_starts_with((string) ($moved['post']['published_at'] ?? ''), '2031-02-03'), 'calendar reschedule moves a draft');
ok(isset($call('POST', 'posts/reschedule', ['id' => $richId, 'date' => '2031-02-03'])['error']), 'a live post cannot be moved in the calendar');
$snip = $call('POST', 'posts/snippets', ['name' => 'Sign-off', 'kind' => 'snippet', 'html' => '<p>Thanks for reading.</p>']);
$tpl = $call('POST', 'posts/snippets', ['name' => 'Review', 'kind' => 'template', 'html' => '<h2>Verdict</h2>']);
ok(count($tpl['snippets']) === 2 && $tpl['snippets'][0]['id'] !== $tpl['snippets'][1]['id'], 'snippets and templates are stored');
$left = $call('DELETE', 'posts/snippets', [], ['id' => (string) $snip['snippets'][0]['id']]);
ok(count($left['snippets']) === 1 && $left['snippets'][0]['name'] === 'Review', 'a snippet can be deleted');
foreach ([$dupId, $richId] as $gone) {
    $call('DELETE', 'posts', [], ['id' => (string) $gone]);
    $call('DELETE', 'posts/trash', [], ['id' => (string) $gone]);
}
$call('POST', 'posts/publish');

// Site and people: co-authors, author pages, priority, password, draft links, languages, import, export
$api->setOption('design', ['author_pages' => true]);
$team = $call('POST', 'posts', ['title' => 'Team post', 'status' => 'published', 'author_name' => 'Ada Lovelace', 'coauthors' => 'Grace Hopper, Ada Lovelace', 'priority' => '0.9', 'published_at' => '2024-06-01 09:00:00', 'body_html' => '<p>By two people.</p>']);
$teamId = (int) $team['post']['id'];
$secret = $call('POST', 'posts', ['title' => 'Locked post', 'status' => 'published', 'password' => 'open-sesame', 'published_at' => '2024-06-02 09:00:00', 'body_html' => '<p>The hidden sentence.</p>']);
$secretId = (int) $secret['post']['id'];
$call('POST', 'posts/publish');
$teamFile = (string) $postBy('id', $teamId)['file'];
$teamHtml = (string) @file_get_contents("$site/posts/$teamFile.html");
ok(str_contains($teamHtml, 'Ada Lovelace, Grace Hopper') && is_file("$site/posts/author/ada-lovelace.html") && is_file("$site/posts/author/grace-hopper.xml"), 'co-authors are listed and get author pages and feeds');
ok(str_contains((string) file_get_contents("$site/posts/author/grace-hopper.html"), 'Team post') && str_contains((string) file_get_contents("$site/posts/author/grace-hopper.html"), 'Posts by Grace Hopper'), 'author page lists the post under the author heading');
$sitemap = (string) file_get_contents("$site/sitemap.xml");
ok(preg_match('#' . preg_quote($teamFile, '#') . '\.html</loc>.*?<priority>0\.9</priority>#s', $sitemap) === 1, 'sitemap carries the post priority');
$lockedFile = (string) $postBy('id', $secretId)['file'];
$lockedHtml = (string) @file_get_contents("$site/posts/$lockedFile.html");
ok(str_contains($lockedHtml, 'data-cms-locked') && !str_contains($lockedHtml, 'hidden sentence') && str_contains($lockedHtml, 'noindex'), 'a password post is published encrypted and noindex');
$parts = explode('.', (string) preg_replace('/^.*data-cms-locked="([^"]+)".*$/s', '$1', $lockedHtml));
$raw = base64_decode($parts[2] ?? '');
$plain = openssl_decrypt(substr($raw, 0, -16), 'aes-256-gcm', hash_pbkdf2('sha256', 'open-sesame', base64_decode($parts[0]), 200000, 32, true), OPENSSL_RAW_DATA, base64_decode($parts[1]), substr($raw, -16));
ok($plain !== false && str_contains($plain, 'hidden sentence'), 'the password opens it');
$everything = (string) @file_get_contents("$site/search-index.json") . (string) @file_get_contents("$site/llms.txt") . (string) @file_get_contents("$site/posts/index.json") . $sitemap;
ok(!str_contains($everything, 'hidden sentence') && !str_contains($sitemap, $lockedFile), 'a password post stays out of search, llms.txt, the json and the sitemap');

// A draft can be shared by a link nobody can guess.
$draft = $call('POST', 'posts', ['title' => 'Shared draft', 'status' => 'draft', 'body_html' => '<p>Not yet.</p>']);
$draftId = (int) $draft['post']['id'];
$shared = $call('POST', 'posts/share', ['id' => $draftId, 'on' => true]);
$previewFile = (string) $postBy('id', $draftId)['page_slug'];
ok(is_file("$site/$previewFile.html") && str_contains((string) file_get_contents("$site/$previewFile.html"), 'Not yet.') && str_contains((string) file_get_contents("$site/$previewFile.html"), 'noindex') && str_contains((string) ($shared['share_url'] ?? ''), 'preview-'), 'a shared draft is published at a private address');
$call('POST', 'posts/publish');
ok(is_file("$site/$previewFile.html") && !str_contains((string) file_get_contents("$site/posts.html"), 'Shared draft') && !str_contains((string) file_get_contents("$site/sitemap.xml"), 'preview-'), 'the link stays after publishing, and the draft stays off the list and the sitemap');
$call('POST', 'posts/share', ['id' => $draftId, 'on' => false]);
ok(!is_file("$site/$previewFile.html") && $postBy('id', $draftId)['share_token'] === '', 'turning the link off removes the page');

// Import: Markdown with front matter and redirects, WordPress export, JSON round trip
$imp = $call('POST', 'posts/import', ['format' => 'markdown', 'documents' => [
    ['name' => '2022-05-04-from-markdown.md', 'text' => "---\ntitle: From Markdown\ndate: 2022-05-04\ntags: [one, two]\nredirect_from:\n  - /old/markdown-post/\n---\nHello **world**.\n"],
    ['name' => 'draft-note.md', 'text' => "---\ndraft: true\n---\nJust a note.\n"],
]]);
ok($imp['created'] === 2, 'markdown import creates both posts: ' . json_encode($imp));
$mdPost = $postBy('title', 'From Markdown');
ok($mdPost !== null && $mdPost['status'] === 'published' && str_starts_with((string) $mdPost['published_at'], '2022-05-04') && $mdPost['tags'] === ['one', 'two'] && str_contains($mdPost['body_html'], '<strong>world</strong>') && !empty($mdPost['file']), 'imported post keeps its date, tags and text and goes live');
ok($postBy('title', 'Draft note')['status'] === 'draft', 'a draft: true file stays a draft and takes its title from the file name');
ok(is_file("$site/old/markdown-post.html") || is_file("$site/old/markdown-post/index.html"), 'the old address redirects to the new post');
$wxr = '<?xml version="1.0"?><rss xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" xmlns:dc="http://purl.org/dc/elements/1.1/"><channel><wp:base_site_url>https://old.example</wp:base_site_url>'
    . '<item><title>WP Post</title><link>https://old.example/2021/03/wp-post/</link><dc:creator>wpuser</dc:creator><content:encoded><![CDATA[First paragraph.' . "\n\n" . 'Second one.]]></content:encoded><excerpt:encoded><![CDATA[Short]]></excerpt:encoded><wp:post_date>2021-03-02 10:00:00</wp:post_date><wp:post_name>wp-post</wp:post_name><wp:status>publish</wp:status><wp:post_type>post</wp:post_type><category domain="post_tag"><![CDATA[wp]]></category><category domain="category"><![CDATA[News]]></category></item>'
    . '<item><title>A page</title><wp:post_type>page</wp:post_type><wp:status>publish</wp:status></item></channel></rss>';
$wp = $call('POST', 'posts/import', ['format' => 'wxr', 'content' => $wxr]);
$wpPost = $postBy('title', 'WP Post');
ok($wp['created'] === 1 && $wpPost !== null && $wpPost['categories'] === ['News'] && str_contains($wpPost['body_html'], '<p>Second one.</p>') && $wpPost['author_name'] === 'wpuser', 'WordPress export imports posts, not pages');
ok(is_file("$site/2021/03/wp-post.html") || is_file("$site/2021/03/wp-post/index.html"), 'the WordPress address redirects');
$export = $call('GET', 'posts/export', [], ['format' => 'json']);
$exported = json_decode((string) $export->bytes, true);
ok(count($exported['posts']) >= 5 && in_array('WP Post', array_column($exported['posts'], 'title'), true), 'JSON export lists the posts');
$zipExport = $call('GET', 'posts/export', [], ['format' => 'markdown']);
$zipFile = tempnam(sys_get_temp_dir(), 'z');
copy((string) $zipExport->path, $zipFile);
$zip = new ZipArchive();
$zip->open($zipFile);
$mdName = null;
for ($i = 0; $i < $zip->numFiles; $i++) { if (str_contains((string) $zip->getNameIndex($i), 'wp-post')) { $mdName = $zip->getNameIndex($i); } }
$mdText = $mdName !== null ? (string) $zip->getFromName($mdName) : '';
ok(str_starts_with($mdText, "---\n") && str_contains($mdText, 'title: "WP Post"') && str_contains($mdText, 'Second one.'), 'Markdown export has front matter and Markdown text');
$zip->close();
unlink($zipFile);
$roundTrip = $call('POST', 'posts/import', ['format' => 'json', 'content' => (string) $export->bytes]);
ok($roundTrip['created'] >= 5, 'the JSON export imports again (as new posts)');

// Sneeze site import: the import.post filter takes posts as drafts, skips duplicate slugs
if (class_exists('PluginHooks') && defined('PluginHooks::IMPORT_POST')) {
    $payload = ['title' => 'Imported by Sneeze', 'slug' => 'imported-by-sneeze', 'html' => '<p><img src="uploads/pic.jpg" alt="a"> Hi <img src="https://cdn.example/x.png" alt="b"></p>', 'excerpt' => 'Short', 'date' => '2020-05-06 07:08:09', 'status' => 'publish', 'categories' => ['News'], 'tags' => ['a', 'b'], 'author' => 'Ann', 'source' => 'wordpress', 'source_url' => '', 'user_id' => 1];
    $first = PluginHooks::filter(PluginHooks::IMPORT_POST, null, $payload);
    $imported = $postBy('title', 'Imported by Sneeze');
    ok(is_array($first) && (int) $first['id'] > 0 && $imported !== null && $imported['status'] === 'draft' && $imported['categories'] === ['News'] && $imported['tags'] === ['a', 'b'] && $imported['author_name'] === 'Ann' && $imported['excerpt'] === 'Short', 'import.post stores a draft post with its fields');
    ok($imported !== null && str_contains($imported['body_html'], 'https://cdn.example/x.png') && str_contains($imported['body_html'], 'uploads/pic.jpg') && $imported['featured_image'] === 'uploads/pic.jpg', 'import.post keeps remote URLs and local media paths');
    $again = PluginHooks::filter(PluginHooks::IMPORT_POST, null, $payload);
    ok(is_array($again) && !empty($again['skipped']) && count(array_filter($call('GET', 'posts')['posts'], static fn (array $p): bool => $p['title'] === 'Imported by Sneeze')) === 1, 'import.post skips a duplicate slug and still reports it');
    $taken = ['id' => 5, 'slug' => 'other'];
    ok(PluginHooks::filter(PluginHooks::IMPORT_POST, $taken, $payload) === $taken, 'import.post leaves a post another plugin already took');
} else {
    echo "skip import.post (host has no such hook)\n";
}

// Languages: a post in another language links to its translation
$call('POST', 'posts/publish');
Languages::save(['default' => 'en', 'items' => [['code' => 'en', 'label' => 'English'], ['code' => 'nb', 'label' => 'Norsk']]]);
$en = $call('POST', 'posts', ['title' => 'Hello there', 'status' => 'published', 'lang' => 'en', 'body_html' => '<p>English.</p>', 'published_at' => '2024-07-01 09:00:00']);
$nb = $call('POST', 'posts', ['title' => 'Hei der', 'status' => 'published', 'lang' => 'nb', 'translation_of' => (int) $en['post']['id'], 'body_html' => '<p>Norsk.</p>', 'published_at' => '2024-07-01 10:00:00']);
CmsStore::forgetPages();
$enPost = $postBy('id', (int) $en['post']['id']);
$nbPost = $postBy('id', (int) $nb['post']['id']);
ok($nbPost['lang'] === 'nb' && $nbPost['translation_group'] > 0 && $nbPost['translation_group'] === $enPost['translation_group'], 'posts keep their language and translation group');
$same = $call('POST', 'posts', ['title' => 'Another English', 'status' => 'draft', 'lang' => 'en', 'translation_of' => (int) $en['post']['id']]);
ok(!isset($same['error']) && $postBy('id', (int) $same['post']['id'])['translation_group'] === 0, 'a second version in one language is refused without stopping the request');
foreach ([(int) $en['post']['id'], (int) $nb['post']['id'], (int) $same['post']['id']] as $gone) {
    $call('DELETE', 'posts', [], ['id' => (string) $gone]);
    $call('DELETE', 'posts/trash', [], ['id' => (string) $gone]);
}
Languages::save(['default' => '', 'items' => []]);
// Put the library back to what the later checks expect.
foreach ($allPosts() as $extra) {
    if (in_array($extra['title'], ['Team post', 'Locked post', 'Shared draft', 'From Markdown', 'Draft note', 'WP Post'], true) || (int) $extra['id'] > $teamId + 4) {
        $call('DELETE', 'posts', [], ['id' => (string) $extra['id']]);
        $call('DELETE', 'posts/trash', [], ['id' => (string) $extra['id']]);
    }
}
$api->setOption('design', null);
$call('POST', 'posts/publish');

// Outside world: share links, comments, webmentions, podcast, Plausible, social image, announcements
$api->setOption('design', ['post_share' => true, 'share_services' => 'mastodon,bluesky,email', 'post_comments' => true, 'post_mentions' => true, 'podcast_enabled' => true, 'podcast_title' => 'The Show', 'podcast_author' => 'Ada', 'plausible' => true, 'post_newsletter' => true]);
$api->setOption('buttondown_username', 'news-letter');
$api->setOption('plausible_site', 'example.org');
$saved = $call('POST', 'settings', ['values' => ['mastodon_instance' => 'mastodon.example', 'plausible_key' => 'secret-key', 'bluesky_handle' => 'me.example'], 'clear' => []]);
ok($api->secret('plausible_key') === 'secret-key' && $api->option('mastodon_instance') === 'mastodon.example', 'CMS Settings saves text and encrypted secrets');
ok(!str_contains(json_encode($saved), 'secret-key') && json_encode($call('GET', 'settings')) !== '' && in_array('mastodon.example', $api->httpHosts(), true), 'CMS Settings never returns secrets; host setting opens http()');
$call('POST', 'settings', ['values' => ['plausible_key' => ''], 'clear' => ['plausible_key']]);
ok($api->secret('plausible_key') === null, 'CMS Settings removes a saved key');
$call('POST', 'settings', ['values' => ['mastodon_instance' => '', 'bluesky_handle' => '']]);
$api->setOption('plausible_site', 'example.org');
$ep = $call('POST', 'posts', ['title' => 'Episode one', 'status' => 'published', 'published_at' => '2024-08-01 09:00:00', 'audio_url' => 'uploads/ep1.mp3', 'audio_duration' => '42', 'episode' => 1, 'tags' => 'audio', 'body_html' => '<p>Listen up.</p>']);
$epId = (int) $ep['post']['id'];
$call('POST', 'posts/publish');
$epFile = (string) $postBy('id', $epId)['file'];
$epHtml = (string) @file_get_contents("$site/posts/$epFile.html");
ok(str_contains($epHtml, 'bsky.app/intent/compose') && str_contains($epHtml, 'mastodon.social/share') && str_contains($epHtml, 'cms-share'), 'share links are on the page');
ok(str_contains($epHtml, 'embed-subscribe/news-letter') && str_contains($epHtml, 'data-domain="example.org"') && str_contains($epHtml, 'plausible.io/js/script.js'), 'newsletter form and Plausible script are on the page');
ok(str_contains($epHtml, 'class="cms-comment-form"') && str_contains($epHtml, 'name="post" value="' . $epId . '"'), 'comment form is on the page');
$podcast = (string) @file_get_contents("$site/podcast.xml");
ok(str_contains($podcast, '<itunes:author>Ada</itunes:author>') && str_contains($podcast, 'ep1.mp3') && str_contains($podcast, '<itunes:duration>00:42:00</itunes:duration>') && str_contains($podcast, '<itunes:episode>1</itunes:episode>') && str_contains($podcast, 'audio/mpeg'), 'podcast feed lists the episode with iTunes tags');

// A visitor comment arrives as a form submission, waits for approval, then shows on the page.
PluginHooks::action('forms.submitted', ['submission_id' => 0, 'form_id' => 'cms-comment', 'fields' => ['post' => (string) $epId, 'name' => 'Visitor', 'comment' => 'Nice <b>one</b>'], 'page_url' => '', 'ip_hash' => 'x', 'created_at' => gmdate('Y-m-d H:i:s')]);
PluginHooks::action('forms.submitted', ['submission_id' => 0, 'form_id' => 'contact', 'fields' => ['post' => (string) $epId, 'comment' => 'Not a comment'], 'page_url' => '', 'ip_hash' => 'x', 'created_at' => gmdate('Y-m-d H:i:s')]);
$pending = $call('GET', 'comments', [], ['status' => 'pending'])['comments'];
ok(count($pending) === 1 && $pending[0]['name'] === 'Visitor' && $pending[0]['post'] === 'Episode one', 'a comment is filed as pending (other forms are left alone)');
ok(!str_contains((string) @file_get_contents("$site/posts/$epFile.html"), 'Nice'), 'a pending comment is not on the page');
$call('POST', 'comments/moderate', ['id' => $pending[0]['id'], 'action' => 'approve']);
$epHtml = (string) @file_get_contents("$site/posts/$epFile.html");
ok(str_contains($epHtml, 'Nice &lt;b&gt;one&lt;/b&gt;') && str_contains($epHtml, 'Comments (1)'), 'an approved comment is written into the page, escaped');
ok(str_contains($epHtml, 'podcast.xml'), 'pages link to the podcast feed once it exists');
$call('POST', 'comments/moderate', ['id' => $pending[0]['id'], 'action' => 'spam']);
ok(!str_contains((string) @file_get_contents("$site/posts/$epFile.html"), 'Nice'), 'a comment marked as spam leaves the page');

// Webmentions: shown from the table; refreshing needs a token.
$api->table('mentions')->insert(['wm_id' => 1, 'target' => 'https://example.test/posts/' . $epFile . '.html', 'source' => 'https://friend.example/note', 'author' => 'A Friend', 'kind' => 'like-of', 'body' => '', 'published' => '2024-08-02']);
$call('POST', 'posts/publish');
ok(str_contains((string) @file_get_contents("$site/posts/$epFile.html"), 'A Friend</a> liked this'), 'webmentions for the post are listed');
ok(isset($call('POST', 'mentions/refresh')['error']), 'refreshing mentions without a token says what is missing');
ok(isset($call('POST', 'posts/announce', ['id' => $epId, 'services' => ['mastodon']])['results']['mastodon']['error']), 'announcing without settings says what is missing');
ok(isset($call('POST', 'posts/newsletter', ['id' => $epId])['error']), 'a newsletter draft without a key says what is missing');
ok($call('GET', 'stats')['configured'] === false, 'stats say they are not set up');

// Social image
if (function_exists('imagettftext') && class_exists('ImageComposer')) {
    $card = $call('POST', 'posts/og-image', ['id' => $epId]);
    ok(!isset($card['error']) && str_starts_with((string) ($card['path'] ?? ''), 'uploads/') && $card['post']['og_image'] === $card['path'], 'a social image is drawn and set: ' . json_encode($card['error'] ?? $card['path'] ?? null));
}

// Turning the podcast off removes the feed; everything above leaves no studio reference except the comment form.
$api->setOption('design', ['post_comments' => false]);
$call('POST', 'posts/publish');
ok(!is_file("$site/podcast.xml"), 'the podcast feed goes away when it is turned off');
$noForm = (string) preg_replace('#<script type="speculationrules">.*?</script>#s', '', (string) @file_get_contents("$site/posts/$epFile.html"));
ok(!preg_match('#sneeze/|plugin-assets|api/plugin|api/forms#', $noForm), 'with comments off the post references nothing in the studio');
$call('DELETE', 'posts', [], ['id' => (string) $epId]);
$call('DELETE', 'posts/trash', [], ['id' => (string) $epId]);
$api->setOption('design', null);
$call('POST', 'posts/publish');

// Archive a non-home page: host rewrites sitemap with scope unpublish; posts must stay, archived page gone
$other = null;
foreach (PageRepository::all() as $p) { if (($p['slug'] ?? '') !== 'index') { $other = $p; break; } }
if ($other === null) { $other = PageRepository::create(['title' => 'About', 'slug' => 'about']); (new Publisher())->publishAll(null); }
$api->archivePage((int) $other['id']);
$sm = (string) file_get_contents("$site/sitemap.xml");
ok(str_contains($sm, '/posts/hello-world-2024-03-01-1000.html'), 'posts survive an unpublish sitemap rewrite');
ok(!str_contains($sm, '/' . $other['slug'] . '.html'), 'archived page left out of sitemap');

// Plugin's own Publish posts route
$r = $call('POST', 'posts/publish');
ok(($r['ok'] ?? false) === true && count($r['posts']) === 3 && $r['index'] === 'posts.html', 'publish posts route');
$sm2 = (string) file_get_contents("$site/sitemap.xml");
ok(str_contains($sm2, '/posts/hello-world-2024-03-01-1000.html') && !str_contains($sm2, '/' . $other['slug'] . '.html'), 'route sitemap: posts in, archived out');
ok(substr_count($sm2, '<url>') === substr_count($sm, '<url>'), 'route sitemap matches host sitemap entries');
$html = (string) file_get_contents("$site/posts/hello-world-2024-03-01-1000.html");
ok(str_contains($html, 'Hello Renamed'), 'post html has title');
ok(PluginHooks::errors() === [], 'no hook errors at end');

// Hand-made files in posts/
file_put_contents("$site/posts/field-notes.html", '<!DOCTYPE html><html><head><title>Field notes</title>'
    . '<meta name="description" content="Notes from the field."><meta property="article:published_time" content="2024-05-05T08:30:00+00:00">'
    . '<meta name="author" content="Kari"><meta property="article:tag" content="travel"></head>'
    . '<body><main><h1>Field notes</h1><img src="img/field.jpg"><p>Body</p></main></body></html>');
file_put_contents("$site/posts/plain-page-2023-02-03.html", '<html><body><h1>Plain page</h1><p>' . str_repeat('word ', 80) . '</p></body></html>');
file_put_contents("$site/posts/hidden.html", '<html><head><title>Hidden</title><meta name="robots" content="noindex"></head><body></body></html>');
file_put_contents("$site/posts/notes.txt", 'not html');
// A CMS file left behind by a post that was deleted before the CMS tracked its files.
file_put_contents("$site/posts/gone-post.html", '<html><body><article class="post-article wrap" itemscope itemtype="https://schema.org/BlogPosting"><h1>Gone</h1></article></body></html>');
$secondId = 0;
foreach ($allPosts() as $row) { if ($row['title'] === 'Second Post') { $secondId = (int) $row['id']; } }
$call('POST', 'posts/publish');
$found = $call('GET', 'posts/files')['files'];
ok(array_column($found, 'file') === ['posts/field-notes.html', 'posts/plain-page-2023-02-03.html'], 'found hand-made files only: ' . json_encode(array_column($found, 'file')));
$json = json_decode((string) file_get_contents("$site/posts/index.json"), true);
$byHref = array_column($json['posts'], null, 'href');
$field = $byHref['/posts/field-notes.html'] ?? [];
ok(($field['title'] ?? '') === 'Field notes' && $field['excerpt'] === 'Notes from the field.' && $field['author'] === 'Kari' && $field['tags'] === ['travel'], 'hand-made file read from its meta tags');
ok(($field['image'] ?? '') === '/posts/img/field.jpg', 'relative image resolved against posts/');
ok(($field['published_at'] ?? '') === date('Y-m-d H:i:s', strtotime('2024-05-05T08:30:00+00:00')), 'published time from article meta');
$plain = $byHref['/posts/plain-page-2023-02-03.html'] ?? [];
ok(($plain['title'] ?? '') === 'Plain page' && ($plain['published_at'] ?? '') === '2023-02-03 00:00:00' && str_ends_with((string) $plain['excerpt'], '…'), 'plain file: h1 title, date from name, short excerpt');
ok(array_column($json['posts'], 'href')[0] === '/posts/field-notes.html', 'hand-made files sort by date with CMS posts');
ok(!isset($byHref['/posts/hidden.html']) && !isset($byHref['/posts/gone-post.html']), 'noindex and old CMS files are not listed');
$listing = (string) file_get_contents("$site/posts.html");
ok(str_contains($listing, 'Field notes') && str_contains($listing, 'Plain page'), 'posts.html lists hand-made files');
ok(str_contains((string) file_get_contents("$site/sitemap.xml"), '/posts/field-notes.html'), 'sitemap lists hand-made files');
ok(str_contains((string) file_get_contents("$site/feed.xml"), '<title>Field notes</title>'), 'feed lists hand-made files');
ok(str_contains((string) file_get_contents("$site/posts/field-notes.html"), '<title>Field notes</title>'), 'hand-made file is left untouched');
// Unpublishing a CMS post leaves its file, but it must not come back as a hand-made post.
$call('POST', 'posts', ['id' => $secondId, 'title' => 'Second Post', 'status' => 'draft', 'body_markdown' => 'Two']);
$call('POST', 'posts/publish');
$hrefs = array_column(json_decode((string) file_get_contents("$site/posts/index.json"), true)['posts'], 'href');
ok(!in_array('/posts/second-post-2024-04-02-1405.html', $hrefs, true), 'an unpublished CMS post is not listed from its old file');
$call('POST', 'posts', ['id' => $secondId, 'title' => 'Second Post', 'status' => 'published', 'body_markdown' => 'Two', 'published_at' => '2024-04-02 14:05:00']);
$call('POST', 'posts/publish');

// Design tab
$state = $call('GET', 'design');
ok($state['options'] === CmsDesign::defaults() && $state['templates']['post']['is_default'] && $state['templates']['posts']['uses_options'], 'design state starts at the defaults');
ok(count($state['posts']) === 3 && $state['templates']['post']['fields'] !== [], 'design state lists posts and fields');
$preview = $call('POST', 'design/preview', ['kind' => 'posts']);
ok(str_contains($preview['html'], 'Field notes'), 'list preview includes hand-made files');
$preview = $call('POST', 'design/preview', ['kind' => 'post', 'post_id' => $helloId, 'options' => ['post_show_back' => false] + CmsDesign::defaults()]);
ok(str_contains($preview['html'], 'Hello Renamed') && !str_contains($preview['html'], 'class="post-article__back"'), 'post preview uses the chosen post and unsaved options');
$preview = $call('POST', 'design/preview', ['kind' => 'posts', 'options' => ['list_layout' => 'cards', 'list_heading' => 'Writing'] + CmsDesign::defaults()]);
ok(str_contains($preview['html'], 'post-list--cards') && str_contains($preview['html'], '<h1>Writing</h1>'), 'list preview uses unsaved options');
ok(str_contains($preview['html'], 'data-cms-posts=""'), 'list preview does not load the live json');
ok($api->option('design', null) === null, 'preview saves nothing');
$code = CmsDesign::defaultTemplate('post');
$preview = $call('POST', 'design/preview', ['kind' => 'post', 'html' => str_replace('<h1 itemprop="headline">', '<h1 class="draft-mark" itemprop="headline">', $code['html']), 'css' => $code['css'], 'js' => '']);
ok(str_contains($preview['html'], 'draft-mark'), 'preview uses unsaved template code');

$state = $call('POST', 'design/options', ['options' => ['list_layout' => 'grid', 'list_heading' => 'Writing', 'post_show_back' => false, 'post_back_label' => 'Back'] + CmsDesign::defaults()]);
ok($state['options']['list_layout'] === 'grid', 'design options saved');
$call('POST', 'posts/publish');
$listing = (string) file_get_contents("$site/posts.html");
ok(str_contains($listing, 'post-list--grid') && str_contains($listing, '<h1>Writing</h1>'), 'saved options reach posts.html');
ok(!str_contains((string) file_get_contents("$site/posts/hello-world-2024-03-01-1000.html"), 'class="post-article__back"'), 'saved options reach post pages');
$call('POST', 'design/options', ['options' => CmsDesign::defaults()]);
$call('POST', 'posts/publish');
ok(str_contains((string) file_get_contents("$site/posts/hello-world-2024-03-01-1000.html"), 'href="/posts.html">← All posts'), 'back link points at posts.html');

$custom = str_replace('<article class="post-article', '<article data-custom="1" class="post-article', $code['html']);
$state = $call('POST', 'design/template', ['kind' => 'post', 'html' => $custom, 'css' => $code['css'], 'js' => '']);
ok($state['templates']['post']['html'] === $custom && !$state['templates']['post']['is_default'], 'template code saved from the Design tab');
$state = $call('GET', 'design');
ok($state['templates']['post']['html'] === $custom, 'an edited template is not upgraded');
ok(($call('POST', 'design/template', ['kind' => 'post', 'html' => ' '])['ok'] ?? true) === false, 'empty template html is refused');
$state = $call('POST', 'design/template', ['kind' => 'post', 'reset' => true]);
ok($state['templates']['post']['is_default'], 'reset restores the default template');
ok(PluginHooks::errors() === [], 'no hook errors after design');

// Tag and category pages, feeds, neighbours, related posts, dates
$call('POST', 'posts', ['id' => $secondId, 'title' => 'Second Post', 'status' => 'published', 'body_markdown' => 'Two', 'published_at' => '2024-04-02 14:05:00', 'tags' => 'Launch, Ærlig', 'categories' => 'News']);
$call('POST', 'posts/publish');
ok(is_file("$site/posts/tag/launch.html") && is_file("$site/posts/tag/launch.xml"), 'tag page and feed written');
ok(is_file("$site/posts/tag/aerlig.html") && is_file("$site/posts/category/news.html"), 'tag slug transliterated, category page written');
$tagPage = (string) file_get_contents("$site/posts/tag/launch.html");
ok(str_contains($tagPage, 'Posts tagged “Launch”') && str_contains($tagPage, 'Hello Renamed') && str_contains($tagPage, 'Second Post') && !str_contains($tagPage, 'Old Post'), 'tag page lists only its posts');
ok(str_contains($tagPage, 'data-cms-tag="Launch"') && str_contains($tagPage, 'href="/posts/tag/launch.xml"'), 'tag page filters the json and links its feed');
$tagFeed = (string) file_get_contents("$site/posts/tag/launch.xml");
ok(substr_count($tagFeed, '<item>') === 2 && str_contains($tagFeed, '/posts/tag/launch.xml'), 'tag feed has its posts');
$hello = (string) file_get_contents("$site/posts/hello-world-2024-03-01-1000.html");
ok(str_contains($hello, 'href="/posts/tag/launch.html" rel="tag">#launch</a>'), 'post page links its tags');
ok(str_contains($hello, 'rel="prev"') && str_contains($hello, 'href="/posts/plain-page-2023-02-03.html" rel="prev"'), 'post page links the older post, hand-made ones too');
ok(str_contains($hello, 'rel="next"') && str_contains($hello, 'class="post-related"'), 'post page links the newer and related posts');
ok(str_contains($hello, '>1 March 2024</time>') && str_contains($hello, 'min read'), 'post date formatted, reading time shown');
$json = json_decode((string) file_get_contents("$site/posts/index.json"), true);
$byHref = array_column($json['posts'], null, 'href');
ok(($byHref['/posts/hello-world-2024-03-01-1000.html']['date'] ?? '') === '1 March 2024' && isset($byHref['/posts/field-notes.html']['text']), 'json has formatted dates and search text');
ok(str_contains((string) ($byHref['/posts/plain-page-2023-02-03.html']['text'] ?? ''), 'word word'), 'hand-made files are searchable');
$listing = (string) file_get_contents("$site/posts.html");
ok(str_contains($listing, 'data-cms-search hidden') && str_contains($listing, 'data-cms-page-size="10"') && str_contains($listing, 'data-cms-more hidden'), 'posts.html has search and paging');

// Old post files become redirects; old tag pages too, and their feeds go away.
$call('POST', 'posts', ['id' => $secondId, 'title' => 'Second Post', 'status' => 'draft', 'body_markdown' => 'Two', 'tags' => 'Launch, Ærlig', 'categories' => 'News']);
$call('POST', 'posts/publish');
$redirectHtml = (string) @file_get_contents("$site/posts/second-post-2024-04-02-1405.html"); ok(str_contains($redirectHtml, 'posts.html'), 'an unpublished post file redirects to posts.html: ' . substr($redirectHtml, 0, 300) . json_encode($api->redirects('cms')));
$ruleRows = array_values(array_filter(Redirects::effective(), fn (array $r): bool => $r['source'] === 'rule' && $r['from_path'] === '/posts/second-post-2024-04-02-1405'));
ok(count($ruleRows) === 1 && $ruleRows[0]['to_url'] === '/posts.html' && (int) $ruleRows[0]['status'] === 302, 'a retired post address redirects through redirects.rules, not a stored row');
ok(count(array_filter(Redirects::all(), fn (array $r): bool => $r['from_path'] === '/posts/second-post-2024-04-02-1405')) === 0, 'no redirect row is stored for it');
ok(!is_file("$site/posts/tag/aerlig.html") && !is_file("$site/posts/tag/aerlig.xml"), 'an empty tag page (generatedPages) and its feed are removed');
ok(is_file("$site/posts/tag/launch.html") && substr_count((string) file_get_contents("$site/posts/tag/launch.xml"), '<item>') === 1, 'other tag pages stay');
ok(!str_contains((string) file_get_contents("$site/sitemap.xml"), 'aerlig'), 'sitemap drops the empty tag');
$found = $call('GET', 'posts/files')['files'];
ok(!in_array('posts/second-post-2024-04-02-1405.html', array_column($found, 'file'), true), 'redirect files are not hand-made posts');

// Scheduled posts: not live until their time, then published on the next CMS visit.
$future = date('Y-m-d H:i:s', time() + 3600);
$r = $call('POST', 'posts', ['title' => 'Later', 'status' => 'published', 'body_markdown' => 'Soon', 'published_at' => str_replace(' ', 'T', substr($future, 0, 16))]);
$laterId = (int) $r['post']['id'];
ok(($r['post']['scheduled'] ?? false) === true && $r['post']['published_at'] === substr($future, 0, 16) . ':00', 'a future date schedules the post');
ok(($r['post']['file'] ?? null) === null, 'a scheduled post gets its file name when it goes live');
$call('POST', 'posts/publish');
ok(count(glob("$site/posts/later-*") ?: []) === 0 && !str_contains((string) file_get_contents("$site/posts.html"), 'Later'), 'a scheduled post is not published early');
ok(($postBy('id', $laterId)['page_publish_at'] ?? '') === gmdate('Y-m-d H:i:s', strtotime(substr($future, 0, 16) . ':00')), 'the post page is scheduled in Sneeze');
$api->updatePage($laterId, ['publish_at' => gmdate('Y-m-d H:i:s', time() - 60), 'meta' => ['published_at' => date('Y-m-d H:i:s', time() - 60)]]);
CmsStore::forgetPages();
$run = Scheduler::run('cli');
ok(empty($run['skipped']) && in_array($laterId, $run['published'], true), 'scheduler published the post page');
CmsStore::forgetPages();
$laterFile = (string) ($postBy('id', $laterId)['file'] ?? '');
ok(str_starts_with($laterFile, 'later-' . date('Y-m-d')), 'file name uses the time it went live: ' . $laterFile);
ok(is_file("$site/posts/$laterFile.html") && str_contains((string) file_get_contents("$site/posts.html"), 'Later'), 'a due post is published on the next scheduler run');
ok(array_filter($allPosts(), fn ($p) => $p['page_publish_at'] !== null) === [], 'nothing else is due');

// Site search and llms.txt list the posts.
Config::set('llms_enabled', true); Config::save();
$api->refreshSiteFiles();
$search = json_decode((string) file_get_contents("$site/" . SiteSearch::FILE), true);
$searchText = json_encode($search, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
ok(str_contains($searchText, 'posts/hello-world-2024-03-01-1000.html"') && str_contains($searchText, 'Field notes'), 'site search lists CMS and hand-made posts: ' . substr($searchText, 0, 400));
ok(!str_contains($searchText, 'Second Post'), 'site search leaves out drafts');
$llms = is_file("$site/llms.txt") ? (string) file_get_contents("$site/llms.txt") : '';
ok(str_contains($llms, '## Posts') && str_contains($llms, 'Hello Renamed') && str_contains($llms, '/posts.html'), 'llms.txt has a Posts section: ' . substr($llms, 0, 200));

// Preview of an unsaved post in the real layout
$preview = $call('POST', 'posts/preview', ['title' => 'Unsaved idea', 'body_markdown' => "Some **bold** text\n\n![pic](" . $bigMedia['path'] . ")", 'tags' => 'launch']);
ok(str_contains($preview['html'], 'Unsaved idea') && str_contains($preview['html'], '<strong>bold</strong>') && str_contains($preview['html'], 'post-article'), 'post preview renders in the Post template');
ok(!is_file("$site/posts/unsaved-idea-" . date('Y-m-d') . '.html') && count($allPosts()) === 5, 'preview saves nothing');
preg_match_all('#<img[^>]+src="([^"]+)"#', $preview['html'], $imgs);
ok($imgs[1] !== [] && !preg_match('#(https?://[^/]+)(/?\1)+#', implode(' ', $imgs[1])), 'preview image URLs are not doubled: ' . implode(' ', $imgs[1]));

// The Quill body: images inserted from the studio are stored by their public path.
$bigId = (int) $bigMedia['id'];
$quillHtml = '<p>From <strong>Quill</strong></p><p><img src="https://studio.example/sneeze/api/media/file/' . $bigId . '?w=320" alt="big"></p>'
    . '<p><img src="api/media/file/' . $bigId . '"><img src="/api/media/file/999999" alt="gone"></p>';
$r = $call('POST', 'posts', ['title' => 'Quill body', 'status' => 'draft', 'body_html' => $quillHtml]);
$quillPost = $r['post'] ?? [];
$stored = (string) ($quillPost['body_html'] ?? '');
ok(substr_count($stored, 'src="' . $bigMedia['path'] . '"') === 2 && !str_contains($stored, 'studio.example'), 'body_html keeps library images by public path: ' . $stored);
ok(str_contains($stored, '<strong>Quill</strong>') && ($quillPost['body_markdown'] ?? null) === '', 'body_html is saved as HTML, not Markdown');
ok(str_contains($stored, '/api/media/file/999999'), 'an image that is not in the library is left as it was');
ok(str_contains((string) ($quillPost['body_editor'] ?? ''), 'api/media/file/' . $bigId), 'the editor gets studio URLs so images show: ' . ($quillPost['body_editor'] ?? ''));
$again = $call('GET', 'posts', [], ['id' => (string) $quillPost['id']]);
ok(($again['post']['body_editor'] ?? '') === ($quillPost['body_editor'] ?? null), 'opening a post gives the same editor body');
$call('DELETE', 'posts', [], ['id' => (string) $quillPost['id']]);
ok(count($allPosts()) === 5, 'Quill test post removed');
$build = (new ReflectionMethod(CmsPlugin::class, 'build'))->invoke(new CmsPlugin());
ok(preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?-\d+$/', $build) === 1, 'studio script build id: ' . $build);

// The additions to Plugin API 5: page fields, dynamic blocks, rebuildPages, renderFeed, head.tags,
// the posts/ prefix, audit details, and media focal points. Older API 5 hosts skip this part.
if (method_exists($api, 'pageField') && method_exists($api, 'rebuildPages')) {
    $c = $api->contributions();
    $keys = array_column($c['page_fields'], 'key');
    ok(array_values(array_intersect(['list_as_post', 'author', 'post_date', 'category', 'tags', 'image'], $keys)) === ['list_as_post', 'author', 'post_date', 'category', 'tags', 'image'], 'page fields declared: ' . implode(',', $keys));
    ok(count($c['page_settings_panels']) === 1 && str_contains((string) $c['page_settings_panels'][0]['html'], 'cms-page-panel'), 'page settings panel registered');
    ok((PageRepository::reservedPrefixes()['posts/'] ?? '') === 'cms', 'posts/ is reserved for the CMS');

    // A Sneeze page listed on posts.html with its post fields.
    $listedPage = PageRepository::create(['title' => 'Launch notes', 'slug' => 'launch-notes', 'seo_description' => 'What we shipped.']);
    $listedId = (int) $listedPage['id'];
    PageRepository::update($listedId, ['meta' => ['cms' => ['list_as_post' => true, 'author' => 'Rune', 'post_date' => '2024-06-01', 'category' => 'Releases', 'tags' => 'launch, notes', 'image' => (string) $bigMedia['path']]]]);
    ok($api->pageMeta($listedId)['author'] === 'Rune' && $api->pageMeta($listedId)['list_as_post'] === true, 'page fields saved from the studio body');
    (new Publisher())->publishPage($listedId, null);
    $json = json_decode((string) file_get_contents("$site/posts/index.json"), true);
    $byHref = array_column($json['posts'], null, 'href');
    $row = $byHref['/launch-notes.html'] ?? [];
    ok(($row['title'] ?? '') === 'Launch notes' && $row['author'] === 'Rune' && $row['categories'] === ['Releases'] && $row['published_at'] === '2024-06-01 00:00:00', 'a listed page is on posts/index.json with its fields');
    ok(str_contains((string) file_get_contents("$site/posts.html"), 'Launch notes') && is_file("$site/posts/category/releases.html"), 'a listed page is on posts.html and gets its category page');
    ok(str_contains((string) file_get_contents("$site/feed.xml"), '/launch-notes.html'), 'a listed page is in the feed');
    $sm = (string) file_get_contents("$site/sitemap.xml");
    ok(substr_count($sm, '/launch-notes.html</loc>') === 1, 'a listed page is in the sitemap once');
    $pageHtml = (string) file_get_contents("$site/launch-notes.html");
    ok(str_contains($pageHtml, 'property="article:published_time"') && str_contains($pageHtml, 'property="article:author" content="Rune"') && str_contains($pageHtml, 'content="article"'), 'head.tags adds article meta to a listed page');
    ok(str_contains($pageHtml, 'property="og:image"') && str_contains($pageHtml, $bigMedia['path']), 'post image is the social image when SEO has none');
    ok(str_contains($pageHtml, 'type="application/rss+xml"') && str_contains($pageHtml, '/feed.xml'), 'head.tags links the posts feed');

    // Dynamic blocks on an ordinary page.
    $types = [];
    foreach ($api->blockTypes() as $t) { $types[(string) preg_replace('/^cms-(tissue-)/', '$1', CmsStore::blockSlug((string) $t['slug']))] = (int) $t['id']; }
    ok(isset($types['cms-latest-posts'], $types['cms-tag-list'], $types['cms-archive']), 'Latest posts, Tag list and Post archive block types exist');
    $home = PageRepository::create(['title' => 'News', 'slug' => 'news']);
    $homeId = (int) $home['id'];
    PageRepository::update($homeId, ['blocks' => [
        ['block_type_id' => $types['cms-latest-posts'], 'data' => ['heading' => 'Latest', 'limit' => 2, 'more_label' => 'All posts']],
        ['block_type_id' => $types['cms-tag-list'], 'data' => ['heading' => 'Topics', 'kind' => 'Tags']],
        ['block_type_id' => $types['cms-archive'], 'data' => ['heading' => 'Archive', 'group' => 'Year']],
    ]]);
    ok(($api->pageMeta($homeId)['shows_posts'] ?? false) === true, 'a page with post blocks is marked on save');
    (new Publisher())->publishPage($homeId, null);
    $news = (string) file_get_contents("$site/news.html");
    ok(str_contains($news, 'cms-latest') && str_contains($news, 'Launch notes') && substr_count($news, 'class="cms-latest__item"') === 2, 'Latest posts block shows the newest two');
    ok(str_contains($news, 'href="/posts/tag/launch.html" rel="tag">launch</a>') && str_contains($news, 'cms-terms__count'), 'Tag list block links tag pages with counts');
    ok(str_contains($news, '<summary>2024 <span class="cms-archive__count">') && str_contains($news, 'Field notes'), 'Archive block groups posts by year');
    // Tissue 3.0 blocks: a paginated Posts list publishes /list/page/2/, and a post change republishes it.
    ok(isset($types['tissue-posts-list'], $types['tissue-pagination'], $types['tissue-toc'], $types['tissue-tag-cloud']), 'tissue-* block types exist');
    $blog = PageRepository::create(['title' => 'Blog', 'slug' => 'blog']);
    PageRepository::update((int) $blog['id'], ['blocks' => [
        ['block_type_id' => $types['tissue-posts-list'], 'data' => ['count' => 1, 'paginate' => 'Yes']],
        ['block_type_id' => $types['tissue-pagination'], 'data' => []],
    ]]);
    (new Publisher())->publishPage((int) $blog['id'], null);
    $blogHtml = (string) file_get_contents("$site/blog.html");
    ok(str_contains($blogHtml, 'tissue-posts__item') && str_contains($blogHtml, 'tissue-pagination') && str_contains($blogHtml, '/blog/page/2/'), 'paginated Posts list links to its second page');
    ok(is_file("$site/blog/page/2/index.html") && !str_contains((string) file_get_contents("$site/blog/page/2/index.html"), '/sneeze/'), 'page 2 is published as a plain static file');
    ok(str_contains($news, 'href="/posts.html">All posts</a>'), 'Latest posts links posts.html');
    // Blocks that need the page around them print nothing when published, but say why in the editor preview.
    $needs = array_values(array_filter(CmsBlocks::definitions(), static fn (array $d): bool => in_array(CmsBlocks::kind((string) $d['slug']), [CmsBlocks::PAGINATION, CmsBlocks::POST_FIELD, CmsBlocks::POST_NAV, CmsBlocks::TOC], true)));
    $hinted = 0;
    foreach ($needs as $d) {
        $spec = CmsBlockTypes::spec($d);
        $hinted += trim((string) $spec['render']([], ['preview' => false])) === '' && str_contains((string) $spec['render']([], ['preview' => true]), 'dashed') ? 1 : 0;
    }
    ok($needs !== [] && $hinted === count($needs), 'empty context blocks show a hint in the editor preview and nothing when published');
    ok(!str_contains($news, 'object-position'), 'no focal point before one is set');

    // Publishing posts republishes the pages that show them.
    $api->updateMedia((int) $bigMedia['id'], ['focal' => ['x' => 30, 'y' => 70], 'crops' => ['sm' => ['x' => 10, 'y' => 10, 'w' => 50, 'h' => 50]], 'alt' => 'Big test image']);
    $r = $call('POST', 'posts', ['title' => 'Fresh news', 'status' => 'published', 'body_markdown' => 'New', 'published_at' => date('Y-m-d H:i:s', time() - 30), 'featured_image' => (string) $bigMedia['path'], 'author_name' => 'Rune']);
    $freshId = (int) $r['post']['id'];
    $r = $call('POST', 'posts/publish');
    ok(($r['pages_republished'] ?? 0) >= 1, 'publish posts republishes pages that list posts: ' . json_encode($r['pages_republished'] ?? null));
    $news = (string) file_get_contents("$site/news.html");
    ok(str_contains($news, 'Fresh news') && str_contains($news, 'object-position:30% 70%'), 'the Latest posts block has the new post and its focal point');
    $fresh = '';
    foreach ($allPosts() as $row) { if ((int) $row['id'] === $freshId) { $fresh = CmsPublish::postPath($row); } }
    $freshHtml = (string) file_get_contents("$site/$fresh");
    ok(str_contains($freshHtml, 'object-position:30% 70%') && str_contains($freshHtml, 'media="(max-width: 640px)"'), 'post page image has the focal point and the small crop');

    // Every block the CMS ships, on one page and on a post page.
    $types = [];
    foreach ($api->blockTypes() as $t) { $types[(string) preg_replace('/^cms-(tissue-)/', '$1', CmsStore::blockSlug((string) $t['slug']))] = (int) $t['id']; }
    $row = fn (string $slug, array $data = []): array => ['block_type_id' => $types[$slug], 'data' => $data];
    $all = PageRepository::create(['title' => 'All blocks', 'slug' => 'all-blocks']);
    PageRepository::update((int) $all['id'], ['blocks' => [
        $row('tissue-posts-list', ['heading' => 'Everything', 'count' => 3, 'show_author' => 'Yes', 'empty_text' => 'Nothing']),
        $row('tissue-latest-posts', ['heading' => 'Newest', 'count' => 2]),
        $row('tissue-categories', ['heading' => 'Cats', 'counts' => 'Yes']),
        $row('tissue-terms', ['heading' => 'Labels', 'kind' => 'Tags', 'counts' => 'Yes']),
        $row('tissue-tag-cloud', ['heading' => 'Cloud', 'kind' => 'Tags', 'counts' => 'Yes']),
        $row('tissue-archives', ['heading' => 'Months', 'group' => 'Month', 'list_posts' => 'Yes']),
        $row('tissue-archive-title', ['title_kind' => 'Archive title', 'level' => 'h2', 'kind' => 'Tag', 'term' => 'launch', 'fallback' => 'Fallback title']),
        $row('tissue-toc', ['label' => 'On this page']),
        $row('tissue-post-field', ['field' => 'Title']),
        $row('tissue-post-nav', []),
        $row('cms-latest-posts', ['heading' => 'Old latest', 'limit' => 1]),
        $row('cms-tag-list', ['heading' => 'Old tags', 'kind' => 'Tags']),
        $row('cms-archive', ['heading' => 'Old archive', 'group' => 'Year']),
        $row('cms-entry', ['title' => 'Entry title', 'excerpt' => 'Entry <b>excerpt</b>', 'body' => '<p>Entry body</p>', 'url' => 'https://example.com/e']),
        $row('cms-list', ['heading' => 'List heading']),
    ]]);
    (new Publisher())->publishPage((int) $all['id'], null);
    $allHtml = (string) preg_replace('#<script type="speculationrules">.*?</script>#s', '', (string) file_get_contents("$site/all-blocks.html"));
    if (getenv('DUMP_BLOCKS')) { fwrite(STDERR, $allHtml . "\n"); }
    ok(!str_contains($allHtml, '{{') && !str_contains($allHtml, '/sneeze/'), 'blocks leave no template tags or studio URLs in the published page');
    ok(substr_count($allHtml, '<article class="tissue-posts__item">') === 3 && str_contains($allHtml, '<h2>Everything</h2>') && str_contains($allHtml, 'tissue-posts__author'), 'Posts list: count, heading and authors');
    ok(str_contains($allHtml, 'tissue-latest__list') && substr_count($allHtml, '<li><a href="/posts/') >= 2, 'Latest posts (compact) lists posts');
    ok(str_contains($allHtml, '<h2>Cats</h2>') && str_contains($allHtml, 'href="/posts/category/releases.html"'), 'Categories list links category pages');
    ok(str_contains($allHtml, '<h2>Labels</h2>') && str_contains($allHtml, 'href="/posts/tag/launch.html">launch</a> <span class="tissue-terms__count">2</span>'), 'Terms list links tags with counts');
    ok(str_contains($allHtml, 'tissue-cloud-5') && str_contains($allHtml, 'tissue-cloud__count'), 'Tag cloud weights tags');
    ok(str_contains($allHtml, 'December 2026 <span class="tissue-archives__count">') && str_contains($allHtml, 'Field notes'), 'Archives group by month with posts');
    ok(str_contains($allHtml, '<h2>Tag: launch</h2>'), 'Archive title names the tag');
    ok(str_contains($allHtml, 'class="cms-latest__item"') && str_contains($allHtml, 'cms-terms__list') && str_contains($allHtml, 'cms-archive__group'), 'the three older CMS blocks still render');
    ok(str_contains($allHtml, '<h2>Entry title</h2>') && str_contains($allHtml, '<p class="lede">Entry <b>excerpt</b></p>') && str_contains($allHtml, '<div class="prose"><p>Entry body</p></div>'), 'CMS entry prints its text area and rich text raw');
    ok(str_contains($allHtml, '<h2>List heading</h2>'), 'CMS list renders without a source');
    // Blocks that read the post around them, placed on a post page.
    $helloPost = $postBy('file', 'hello-world-2024-03-01-1000');
    $helloId = (int) $helloPost['id'];
    $helloPage = PageRepository::get($helloId, true);
    $keepBlocks = array_map(fn (array $b): array => ['block_type_id' => (int) $b['block_type_id'], 'data' => ($b['data']['body'] ?? null) === '<h1>Hi</h1>' ? ['body' => '<h2>Intro</h2><p>Text</p><h3>Details</h3><p>More</p>'] : $b['data']], $helloPage['blocks']);
    PageRepository::update($helloId, ['blocks' => [
        $row('tissue-toc', ['label' => 'On this page', 'min' => 1]),
        ...$keepBlocks,
        $row('tissue-post-field', ['field' => 'Title', 'heading_level' => 'h2']),
        $row('tissue-post-field', ['field' => 'Date']),
        $row('tissue-post-field', ['field' => 'Excerpt']),
        $row('tissue-post-field', ['field' => 'Author name']),
        $row('tissue-post-field', ['field' => 'Featured image']),
        $row('tissue-post-field', ['field' => 'Categories']),
        $row('tissue-post-field', ['field' => 'Tags']),
        $row('tissue-post-field', ['field' => 'Time to read']),
        $row('tissue-post-field', ['field' => 'Read more link']),
        $row('tissue-post-nav', ['older_label' => 'Before', 'newer_label' => 'After']),
    ]]);
    (new Publisher())->publishPage($helloId, null);
    $helloHtml = (string) file_get_contents("$site/posts/hello-world-2024-03-01-1000.html");
    if (getenv('DUMP_BLOCKS')) { fwrite(STDERR, "=====POST=====\n" . $helloHtml . "\n"); }
    // Tags and categories are also Sneeze taxonomies, so templates can print {{page.terms.tag}}.
    $tagTerms = $api->taxonomy('tag')->termsFor($helloId);
    ok(array_column($tagTerms, 'name') === ['launch'], 'a post\'s tags are mirrored into the tag taxonomy: ' . json_encode($tagTerms));
    ok(in_array($listedId, $api->taxonomy('tag')->pagesFor('launch'), true) && array_column($api->taxonomy('category')->termsFor($listedId), 'name') === ['Releases'], 'a listed page\'s tags and category are terms too');
    // Block types saved by 3.0.0 (plain rows, "tissue-*" slugs) become code-shipped types in place.
    $pdo = Database::pdo();
    $before = $pdo->query("SELECT id, slug FROM block_types WHERE slug LIKE 'cms-%'")->fetchAll(PDO::FETCH_KEY_PAIR);
    $tocId = (int) array_search('cms-tissue-toc', $before, true);
    $pdo->exec("UPDATE block_types SET is_system = 0, slug = REPLACE(slug, 'cms-tissue-', 'tissue-') WHERE slug LIKE 'cms-tissue-%'");
    $pdo->exec("UPDATE block_types SET is_system = 0 WHERE slug IN ('cms-latest-posts', 'cms-list', 'cms-entry', 'cms-post-body')");
    $api->setOption('block_types_api7', false);
    $migrate = new CmsPlugin();
    (new ReflectionMethod($migrate, 'registerBlockTypes'))->invoke($migrate, $api);
    $after = $pdo->query("SELECT id, slug, is_system FROM block_types WHERE slug LIKE 'cms-%'")->fetchAll();
    $bySlug = array_column($after, null, 'slug');
    ok($tocId > 0 && (int) ($bySlug['cms-tissue-toc']['id'] ?? 0) === $tocId && !isset($bySlug['tissue-toc']), 'an old tissue-* block type keeps its id and takes the cms- slug');
    ok((int) $bySlug['cms-tissue-toc']['is_system'] === 2 && (int) $bySlug['cms-latest-posts']['is_system'] === 2 && (int) $bySlug['cms-entry']['is_system'] === 2 && (int) $bySlug['cms-post-body']['is_system'] === 2, 'adopted block types are managed by the plugin');
    ok(count($pdo->query("SELECT slug FROM block_types WHERE slug LIKE 'cms-tissue-%'")->fetchAll()) === 11 && count($after) === count($before), 'the migration adds no second copy of any block type');
    (new Publisher())->publishPage((int) $all['id'], null);
    ok(str_contains((string) file_get_contents("$site/all-blocks.html"), '<h2>Tag: launch</h2>'), 'a page that used an old block type still renders it');
    ok(str_contains($helloHtml, '<p class="tissue-toc__title">On this page</p>') && str_contains($helloHtml, 'href="#intro">Intro</a>') && str_contains($helloHtml, 'href="#details">Details</a>') && str_contains($helloHtml, 'id="intro"'), 'Table of contents lists the headings and the headings get anchors');
    ok(str_contains($helloHtml, 'tissue-field__title') && str_contains($helloHtml, 'tissue-field__date') && str_contains($helloHtml, 'tissue-field__terms') && str_contains($helloHtml, 'tissue-field__time') && str_contains($helloHtml, 'tissue-field__more'), 'Post field shows the title, date, tags, reading time and read-more link');
    ok(str_contains($helloHtml, '<span>Before</span> Plain page') && str_contains($helloHtml, '<span>After</span> Field notes'), 'Previous / next post uses its labels and the neighbouring posts');
    $helloImage = (string) ($helloPost['featured_image'] ?? '');
    ok($helloImage === '' || substr_count($helloHtml, '<picture>') >= 2, 'Post field shows the featured image');
    ok(str_contains($freshHtml, 'alt="Big test image"') && str_contains($freshHtml, 'property="article:author" content="Rune"'), 'post page has the library alt text and article meta');
    $json = json_decode((string) file_get_contents("$site/posts/index.json"), true);
    $first = $json['posts'][0] ?? [];
    ok(($first['image_style'] ?? '') === 'object-position:30% 70%', 'posts/index.json carries the focal point: ' . json_encode($first['image_style'] ?? null));
    $crop = array_values(array_filter($first['image_sources'] ?? [], static fn ($s) => ($s['media'] ?? '') === '(max-width: 640px)'));
    ok($crop !== [] && str_starts_with((string) $crop[0]['srcset'], '/uploads/') && str_contains((string) $crop[0]['srcset'], '-crop-sm'), 'posts/index.json carries the small crop: ' . json_encode($first['image_sources'] ?? null));

    // Feeds come from renderFeed.
    $feed = (string) file_get_contents("$site/feed.xml");
    ok(str_contains($feed, '<rss version="2.0"') && str_contains($feed, 'Fresh news') && str_contains($feed, '#page-' . $listedId), 'feed.xml is rendered by Sneeze, pages keep a stable id');

    // Renaming a listed page is logged with the old and new address.
    PageRepository::update($listedId, ['slug' => 'launch-notes-2024']);
    (new Publisher())->publishPage($listedId, null);
    $hrefs = array_column(json_decode((string) file_get_contents("$site/posts/index.json"), true)['posts'], 'href');
    ok(in_array('/launch-notes-2024.html', $hrefs, true) && !in_array('/launch-notes.html', $hrefs, true), 'a renamed listed page moves on posts.html');
    $entries = $api->activity(['source' => 'cms', 'limit' => 200])['entries'];
    $byAction = [];
    foreach ($entries as $e) { $byAction[$e['action']][] = $e; }
    $renamed = $byAction['cms.page_renamed'][0]['details'] ?? [];
    ok(($renamed['changes']['slug'] ?? null) === ['launch-notes', 'launch-notes-2024'], 'rename is in the activity log with old_slug');
    $created = $byAction['cms.post_created'][0]['details'] ?? [];
    ok(str_contains((string) ($created['label'] ?? ''), 'Fresh news') && ($created['changes']['title'][1] ?? '') === 'Fresh news', 'post create has a label and changes');
    ok(str_starts_with((string) ($byAction['cms.publish'][0]['details']['label'] ?? ''), 'Published '), 'publish has a label');

    // Unlisting takes the page off posts.html on its next publish.
    PageRepository::update($listedId, ['meta' => ['cms' => ['list_as_post' => false]]]);
    (new Publisher())->publishPage($listedId, null);
    ok(!str_contains((string) file_get_contents("$site/posts/index.json"), 'launch-notes'), 'an unlisted page leaves posts.html');
    $api->updateMedia((int) $bigMedia['id'], ['focal' => null, 'crops' => [], 'alt' => '']);
    $call('DELETE', 'posts', [], ['id' => (string) $freshId]);
    $call('POST', 'posts/publish');
    ok(PluginHooks::errors() === [], 'no hook errors after the extended API checks: ' . json_encode(PluginHooks::errors()));
} else {
    echo "skip extended Plugin API 5 checks (host has no page fields)\n";
    // Without block.data the dynamic blocks are filled through compile.blocks.
    $types = [];
    foreach ($api->blockTypes() as $t) { $types[(string) preg_replace('/^cms-(tissue-)/', '$1', CmsStore::blockSlug((string) $t['slug']))] = (int) $t['id']; }
    $news = PageRepository::create(['title' => 'News', 'slug' => 'news']);
    PageRepository::update((int) $news['id'], ['blocks' => [['block_type_id' => $types['cms-latest-posts'], 'data' => ['heading' => 'Latest', 'limit' => 2]]]]);
    (new Publisher())->publishPage((int) $news['id'], null);
    ok(substr_count((string) file_get_contents("$site/news.html"), 'class="cms-latest__item"') === 2, 'Latest posts block works on an older API 5 host');
}

// Revisions: each save keeps the version before it.
$r = $call('POST', 'posts', ['title' => 'Rev one', 'status' => 'draft', 'body_html' => '<p>First</p>']);
$revId = (int) $r['post']['id'];
$call('POST', 'posts', ['id' => $revId, 'title' => 'Rev two', 'status' => 'draft', 'body_html' => '<p>Second</p>']);
$call('POST', 'posts', ['id' => $revId, 'title' => 'Rev three', 'status' => 'draft', 'body_html' => '<p>Third</p>']);
$call('POST', 'posts', ['id' => $revId, 'title' => 'Rev three', 'status' => 'draft', 'body_html' => '<p>Third</p>']);
$r = $call('GET', 'posts/revisions', [], ['id' => (string) $revId]);
ok(($r['history'] ?? false) === true && $r['revisions'] === [], 'versions are Sneeze page history now');
ok(count(PageHistory::checkpoints($revId)) >= 1, 'saves are kept in the page history: ' . count(PageHistory::checkpoints($revId)));

// Pinned posts and series.
$seriesIds = [];
foreach (['2025-05-01 09:00:00' => 'Trip day one', '2025-05-02 09:00:00' => 'Trip day two', '2025-05-03 09:00:00' => 'Trip day three'] as $at => $title) {
    $r = $call('POST', 'posts', ['title' => $title, 'status' => 'published', 'body_html' => '<p>' . $title . '</p>', 'published_at' => $at, 'series' => 'Road trip']);
    $seriesIds[] = (int) $r['post']['id'];
}
$r = $call('POST', 'posts', ['title' => 'Pinned note', 'status' => 'published', 'body_html' => '<p>Read me first</p>', 'published_at' => '2020-01-01 09:00:00', 'pinned' => true]);
$pinnedId = (int) $r['post']['id'];
ok(($r['post']['pinned'] ?? null) === true && ($postBy('id', $pinnedId)['series'] ?? null) === '', 'pinned is stored');
$call('POST', 'posts/publish');
$json = json_decode((string) file_get_contents("$site/posts/index.json"), true);
ok(($json['posts'][0]['title'] ?? '') === 'Pinned note' && $json['posts'][0]['pinned'] === true && $json['posts'][1]['pinned'] === false, 'pinned post leads posts/index.json');
$listing = (string) file_get_contents("$site/posts.html");
ok(strpos($listing, 'Pinned note') < strpos($listing, 'Trip day three') && str_contains($listing, 'post-list__pinned') && str_contains($listing, 'is-pinned'), 'pinned post leads posts.html with its label');
$feed = (string) file_get_contents("$site/feed.xml");
ok(strpos($feed, 'Trip day three') < strpos($feed, 'Pinned note'), 'the feed stays by date');
$dayTwo = (string) file_get_contents($site . '/posts/trip-day-two-2025-05-02-0900.html');
ok(str_contains($dayTwo, 'Part 2 of 3 in “Road trip”') || str_contains($dayTwo, 'Part 2 of 3 in &ldquo;Road trip&rdquo;') || str_contains($dayTwo, 'Part 2 of 3 in &#8220;Road trip&#8221;'), 'post page says which part of the series it is');
ok(str_contains($dayTwo, 'href="/posts/trip-day-one-2025-05-01-0900.html"><span>← Previous part</span>') && str_contains($dayTwo, 'href="/posts/trip-day-three-2025-05-03-0900.html"><span>Next part →</span>'), 'previous and next part links');
ok(substr_count($dayTwo, '<li') >= 3 && str_contains($dayTwo, 'aria-current="page"'), 'series box lists every part');
$oldPage = (string) file_get_contents("$site/posts/old-post.html");
ok(!str_contains($oldPage, 'class="post-series"'), 'posts outside a series get no series box');

// Bulk actions.
$r = $call('POST', 'posts/bulk', ['ids' => $seriesIds, 'action' => 'add_tag', 'value' => 'roadtrip']);
ok(($r['changed'] ?? 0) === 3 && $r['published'] === false, 'bulk add tag saves without publishing');
$tagged = array_filter($allPosts(), static fn (array $p): bool => in_array('roadtrip', (array) ($p['tags'] ?? []), true));
ok(count($tagged) === 3, 'bulk add tag tags every post');
$r = $call('POST', 'posts/bulk', ['ids' => [$seriesIds[2]], 'action' => 'unpublish']);
ok(($r['published'] ?? false) === true && str_contains((string) file_get_contents($site . '/posts/trip-day-three-2025-05-03-0900.html'), 'url=../posts.html'), 'bulk unpublish takes the post off the site');
ok(str_contains((string) file_get_contents($site . '/posts/trip-day-two-2025-05-02-0900.html'), 'Part 2 of 2'), 'the series follows');
ok(is_file("$site/posts/tag/roadtrip.html"), 'bulk tags reach the site at the publish');
$r = $call('POST', 'posts/bulk', ['ids' => [$seriesIds[2]], 'action' => 'publish']);
ok(($r['published'] ?? false) === true && str_contains((string) file_get_contents($site . '/posts/trip-day-three-2025-05-03-0900.html'), 'Trip day three'), 'bulk publish puts it back at its address');
$r = $call('POST', 'posts/bulk', ['ids' => [$pinnedId], 'action' => 'unpin']);
$call('POST', 'posts/publish');
$json = json_decode((string) file_get_contents("$site/posts/index.json"), true);
ok(($json['posts'][0]['title'] ?? '') !== 'Pinned note', 'unpinned post goes back to its date');
ok(($call('POST', 'posts/bulk', ['ids' => [$pinnedId], 'action' => 'add_tag'])['ok'] ?? null) === false, 'a tag action needs a tag');
ok(count(PageHistory::checkpoints($pinnedId)) >= 1, 'bulk changes keep a version in the page history');

// Trash: delete moves a post there, restore brings it back as a draft, 30 days purge it.
$r = $call('DELETE', 'posts', [], ['id' => (string) $seriesIds[2]]);
ok(($r['trashed'] ?? false) === true, 'delete moves to the trash');
$listed = $call('GET', 'posts');
ok(!in_array($seriesIds[2], array_map('intval', array_column($listed['posts'], 'id')), true) && $listed['trash_count'] >= 1, 'trashed post leaves the post list');
$trash = $call('GET', 'posts/trash');
ok(in_array($seriesIds[2], array_map('intval', array_column($trash['posts'], 'id')), true) && !isset($trash['posts'][0]['body_html']) && $trash['days'] === 30, 'trash lists it with when it goes');
$call('POST', 'posts/publish');
$trashedHtml = (string) @file_get_contents($site . '/posts/trip-day-three-2025-05-03-0900.html');
ok(str_contains($trashedHtml, 'url=../posts.html'), 'a trashed post leaves the site at the next publish: ' . json_encode($api->redirects('cms')) . json_encode($call('POST', 'posts/publish')['warnings'] ?? null) . json_encode($postBy('id', $seriesIds[2])) . json_encode(array_map(fn($p) => [$p['id'], $p['redirect_id'], $p['page_status']], (new CmsStore($api))->trash())));
$r = $call('POST', 'posts/restore', ['id' => $seriesIds[2]]);
ok(($r['post']['status'] ?? '') === 'draft' && ($r['post']['file'] ?? '') === 'trip-day-three-2025-05-03-0900', 'restore brings it back as a draft with its address');
$r = $call('POST', 'posts/bulk', ['ids' => [$seriesIds[2], $revId], 'action' => 'trash']);
ok(($r['changed'] ?? 0) === 2, 'bulk trash');
$api->setPageMeta($revId, 'trashed_at', date('Y-m-d H:i:s', time() - 31 * 86400));
CmsStore::forgetPages();
$call('GET', 'posts');
CmsStore::forgetPages();
$trashIds = array_map(fn ($p) => (int) $p['id'], (new CmsStore($api))->trash());
ok(!in_array($revId, $trashIds, true) && in_array($seriesIds[2], $trashIds, true), 'posts older than 30 days in the trash are deleted');
$gone = Database::pdo()->query('SELECT COUNT(*) FROM pages WHERE id = ' . $revId)->fetchColumn();
ok((int) $gone === 0, 'their page goes with them');
$r = $call('DELETE', 'posts/trash', [], ['all' => '1']);
CmsStore::forgetPages();
ok(($r['deleted'] ?? 0) >= 1 && (new CmsStore($api))->trash() === [], 'empty the trash');
$audit = Database::pdo()->query("SELECT action FROM audit_log WHERE action LIKE 'cms.%'")->fetchAll(PDO::FETCH_COLUMN);
ok(in_array('cms.post_trashed', $audit, true) && in_array('cms.post_restored', $audit, true) && in_array('cms.post_purged', $audit, true) && in_array('cms.posts_bulk', $audit, true), 'trash and bulk actions are in the activity log');
$call('POST', 'posts/publish');
ok(PluginHooks::errors() === [], 'no hook errors after trash and bulk: ' . json_encode(PluginHooks::errors()));

// Deploys send the CMS files and everything in posts/
$deploy = Deployer::fileSet();
foreach (['posts.html', 'posts/index.json', 'feed.xml', 'posts/tag/launch.html', 'posts/tag/launch.xml', 'posts/field-notes.html', 'posts/second-post-2024-04-02-1405.html', "posts/$laterFile.html"] as $path) {
    ok(isset($deploy[$path]), "deploy sends $path");
}

// Nothing published may depend on the studio, now with tag pages and redirects too.
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site, FilesystemIterator::SKIP_DOTS));
$leaks = [];
foreach ($it as $file) {
    if (!preg_match('/\.(html|json|xml)$/', (string) $file)) continue;
    // Sneeze core's speculation rules only exclude /sneeze/ from prefetching; they depend on nothing.
    $text = (string) preg_replace('#<script type="speculationrules">.*?</script>#s', '', (string) file_get_contents((string) $file));
    if (str_contains($text, '/sneeze/') || str_contains($text, 'api/media') || str_contains($text, 'plugin-assets') || str_contains($text, 'api/plugin')) {
        $leaks[] = substr((string) $file, strlen($site));
    }
}
ok($leaks === [], 'still no published file references the studio: ' . implode(', ', $leaks));
ok(PluginHooks::errors() === [], 'no hook errors before uninstall: ' . json_encode(PluginHooks::errors()));

// Lifecycle: enable is safe to repeat; uninstall removes only what the CMS wrote.
$plugin = new CmsPlugin();
$plugin->onEnable($api);
$plugin->onEnable($api);
$count = 0;
foreach ($api->templates() as $t) { if (in_array($t['slug'], ['post', 'posts'], true)) { $count++; } }
ok($count === 2, 'enable keeps one Post and one Posts template');
$plugin->onDisable($api);
ok(is_file("$site/posts.html"), 'disable keeps published files');
$plugin->onUninstall($api);
ok(!is_file("$site/posts.html") && !is_file("$site/posts/index.json") && !is_file("$site/feed.xml") && !is_file("$site/posts/index.html"), 'uninstall removes posts.html, the json, the feed, and the redirect');
ok(is_file("$site/posts/hello-world-2024-03-01-1000.html") && is_file("$site/posts/old-post.html"), 'uninstall keeps post pages: they are Sneeze pages and stay as ordinary pages');
ok(!is_file("$site/posts/tag/launch.html") && !is_file("$site/posts/tag/launch.xml") && !is_file("$site/posts/tag/aerlig.html"), 'uninstall removes tag pages and feeds');
ok(is_file("$site/posts/field-notes.html") && is_file("$site/posts/plain-page-2023-02-03.html") && is_file("$site/posts/notes.txt"), 'uninstall keeps hand-made files');
$audit = Database::pdo()->query("SELECT action FROM audit_log WHERE action LIKE 'cms.%'")->fetchAll(PDO::FETCH_COLUMN);
ok(in_array('cms.publish', $audit, true) && in_array('cms.uninstall', $audit, true) && in_array('cms.migrated', $audit, true), 'actions are in the audit log');

// Orphans: files in posts/ with no post, and posts whose file is gone
$orphans = $call('GET', 'posts/orphans');
$byName = array_column($orphans['files'], null, 'name');
ok(array_intersect(['field-notes', 'gone-post', 'hidden', 'plain-page-2023-02-03'], array_keys($byName)) === ['field-notes', 'gone-post', 'hidden', 'plain-page-2023-02-03'] && !isset($byName['index']) && !isset($byName['hello-world-2024-03-01-1000']), 'orphans list files without a post');
ok($byName['gone-post']['kind'] === 'leftover' && $byName['field-notes']['kind'] === 'file', 'orphans tell CMS leftovers from hand-made files');
ok($byName['field-notes']['title'] === 'Field notes' && $orphans['missing'] === [], 'orphan rows carry the title; no post misses its file');
$call('POST', 'posts/orphans', ['action' => 'ignore', 'files' => ['hidden', 'nope']]);
$orphans = $call('GET', 'posts/orphans');
ok(array_column($orphans['files'], 'ignored', 'name')['hidden'] === true, 'ignore keeps the file listed but marked');
$call('POST', 'posts/orphans', ['action' => 'unignore', 'files' => ['hidden']]);
$bad = $call('POST', 'posts/orphans', ['action' => 'delete', 'files' => ['../config', 'index', 'hello-world-2024-03-01-1000']]);
ok(isset($bad['error']) && is_file("$site/posts/hello-world-2024-03-01-1000.html"), 'delete refuses names that are not orphans');
$adopted = $call('POST', 'posts/orphans', ['action' => 'adopt', 'files' => ['field-notes']]);
ok(($adopted['done'] ?? 0) === 1 && ($adopted['errors'] ?? ['x']) === [], 'adopt makes a post: ' . json_encode($adopted['errors'] ?? $adopted));
$field = null;
foreach ($allPosts() as $row) { if ($row['title'] === 'Field notes') { $field = $row; } }
ok($field !== null && $field['file'] === 'field-notes' && $field['status'] === 'published' && $field['author_name'] === 'Kari' && $field['tags'] === ['travel'], 'adopted post keeps title, author, tags and file name');
ok(str_contains((string) file_get_contents("$site/posts/field-notes.html"), 'BlogPosting') && str_contains((string) file_get_contents("$site/posts/field-notes.html"), 'Body'), 'adopted file is now the post page, same address');
ok(!isset(array_column($call('GET', 'posts/orphans')['files'], null, 'name')['field-notes']), 'adopted file is no longer an orphan');
$del = $call('POST', 'posts/orphans', ['action' => 'delete', 'files' => ['gone-post']]);
ok(($del['done'] ?? 0) === 1 && !is_file("$site/posts/gone-post.html"), 'delete removes the file');
// A post whose file is gone
$helloId = 0;
foreach ($allPosts() as $row) { if ($row['title'] === 'Hello Renamed') { $helloId = (int) $row['id']; } }
unlink("$site/posts/hello-world-2024-03-01-1000.html");
$orphans = $call('GET', 'posts/orphans');
ok(array_column($orphans['missing'], 'title') === ['Hello Renamed'], 'a live post without its file is reported');
$fix = $call('POST', 'posts/orphans', ['action' => 'rebuild', 'ids' => [$helloId]]);
ok(is_file("$site/posts/hello-world-2024-03-01-1000.html") && $fix['report']['missing'] === [], 'rebuild writes the missing file again');
$call('POST', 'posts/publish');

// posts.html as an ordinary page: the button's route creates it, and the file exists after the first publish.
$made = $call('POST', 'posts/page');
ok(($made['created'] ?? false) === true && (int) ($made['id'] ?? 0) > 0, 'posts/page creates the posts page: ' . json_encode($made));
$postsHtml = (string) @file_get_contents("$site/posts.html");
ok($postsHtml !== '' && str_contains($postsHtml, 'tissue-posts__item') && !str_contains($postsHtml, 'cms-search') && !preg_match('#(?:href|src)="/sneeze/#', $postsHtml), 'posts.html comes from the page after the first publish');
$again = $call('POST', 'posts/page');
ok(($again['created'] ?? true) === false && (int) $again['id'] === (int) $made['id'], 'posts/page finds the page the second time');
@unlink("$site/posts.html");
(new Publisher())->publishPage((int) $made['id'], null);
ok(is_file("$site/posts.html"), 'a publish that leaves no posts.html is repeated once');
$design = $call('GET', 'design');
ok((int) ($design['posts_page']['id'] ?? 0) === (int) $made['id'], 'design state names the posts page');

if (getenv('KEEP_SITE')) {
    echo "site: $site\n";
}
echo $fail ? "$fail failed\n" : "all passed\n";
exit($fail ? 1 : 0);
