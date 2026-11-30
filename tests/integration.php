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
ok($manifest['api'] === PluginApi::VERSION, 'manifest parses with api ' . PluginApi::VERSION);
require "$tissue/Plugin.php";
$api = PluginApi::forPlugin($manifest, $pluginDir);

// Data from an earlier version: a published post without a stored file name,
// and the old Posts template.
$api->setOption('posts', [[
    'id' => 1, 'title' => 'Old Post', 'slug' => 'old-post', 'status' => 'published',
    'body_markdown' => 'Old', 'body_html' => '<p>Old</p>', 'published_at' => '2023-01-01 08:00:00',
    'updated_at' => '2023-01-01 08:00:00', 'excerpt' => 'From before',
]]);
$api->setOption('next_post_id', 2);
$api->saveTemplate(['name' => 'Posts', 'slug' => 'posts', 'html' => CmsPublish::legacyIndexTemplateHtml(), 'css' => '', 'js' => '']);

(new CmsPlugin())->boot($api);
$c = $api->contributions();
ok(count($c['workspaces']) === 1 && $c['workspaces'][0]['section'] === 'content', 'workspace in content section');
ok(count($c['write_panels']) === 1 && count($c['side_tabs']) === 0, 'binding is a write panel');
ok(PluginHooks::errors() === [], 'no hook errors after boot');
$stored = $api->option('posts');
ok(($stored[0]['file'] ?? '') === 'old-post', 'existing published post keeps its slug as file name');
$tpl = null;
foreach ($api->templates() as $t) { if ($t['slug'] === 'posts') { $tpl = $api->template((int) $t['id']); } }
ok($tpl !== null && str_contains((string) $tpl['html'], 'data-cms-posts') && str_contains((string) $tpl['js'], 'fetch('), 'untouched Posts template upgraded');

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
ok(substr_count($sm, '<url>') === count(PageRepository::active()) + 4, 'sitemap = active pages + posts.html + 3 posts');

// Nothing published may depend on the studio, so deleting sneeze/ keeps the site working.
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site, FilesystemIterator::SKIP_DOTS));
$leaks = [];
foreach ($it as $file) {
    if (!preg_match('/\.(html|json|xml)$/', (string) $file)) continue;
    $text = (string) file_get_contents((string) $file);
    if (str_contains($text, '/sneeze/') || str_contains($text, 'api/media') || str_contains($text, 'plugin-assets') || str_contains($text, 'api/plugin')) {
        $leaks[] = substr((string) $file, strlen($site));
    }
}
ok($leaks === [], 'no published file references the studio: ' . implode(', ', $leaks));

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

if (getenv('KEEP_SITE')) {
    echo "site: $site\n";
}
echo $fail ? "$fail failed\n" : "all passed\n";
exit($fail ? 1 : 0);
