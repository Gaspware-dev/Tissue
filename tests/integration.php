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
(new CmsPlugin())->boot($api);
$c = $api->contributions();
ok(count($c['workspaces']) === 1 && $c['workspaces'][0]['section'] === 'content', 'workspace in content section');
ok(count($c['write_panels']) === 1 && count($c['side_tabs']) === 0, 'binding is a write panel');
ok(PluginHooks::errors() === [], 'no hook errors after boot');

$routes = (new ReflectionClass(Plugins::class))->getStaticPropertyValue('routes');
$call = fn (string $m, string $p, array $body = [], array $q = []) => ($routes["$m cms $p"]['handler'])($body, $q, []);
$r = $call('POST', 'posts', ['title' => 'Hello World', 'status' => 'published', 'body_markdown' => '# Hi', 'published_at' => '2024-03-01 10:00:00']);
ok(($r['post']['slug'] ?? '') === 'hello-world', 'post saved');
$call('POST', 'posts', ['title' => 'Draft one', 'status' => 'draft']);

// Host publish-all fires sitemap.urls then publish.finished
(new Publisher())->publishAll(null);
ok(PluginHooks::errors() === [], 'no hook errors after publish all: ' . json_encode(PluginHooks::errors()));
ok(is_file("$site/posts/hello-world.html"), 'post file written');
ok(!is_file("$site/posts/draft-one.html"), 'draft not written');
ok(is_file("$site/posts/index.html") && is_file("$site/feed.xml"), 'index and feed written');
$sm = (string) file_get_contents("$site/sitemap.xml");
ok(str_contains($sm, '/posts/hello-world.html') && str_contains($sm, '/posts/index.html'), 'host sitemap includes posts');
ok(!str_contains($sm, 'draft-one'), 'sitemap excludes drafts');
ok(substr_count($sm, '<url>') === count(PageRepository::active()) + 2, 'sitemap = active pages + index + 1 post');

// Archive a non-home page: host rewrites sitemap with scope unpublish; posts must stay, archived page gone
$other = null;
foreach (PageRepository::all() as $p) { if (($p['slug'] ?? '') !== 'index') { $other = $p; break; } }
if ($other === null) { $other = PageRepository::create(['title' => 'About', 'slug' => 'about']); (new Publisher())->publishAll(null); }
$api->archivePage((int) $other['id']);
$sm = (string) file_get_contents("$site/sitemap.xml");
ok(str_contains($sm, '/posts/hello-world.html'), 'posts survive an unpublish sitemap rewrite');
ok(!str_contains($sm, '/' . $other['slug'] . '.html'), 'archived page left out of sitemap');

// Plugin's own Publish posts route
$r = $call('POST', 'posts/publish');
ok(($r['ok'] ?? false) === true && count($r['posts']) === 1, 'publish posts route');
$sm2 = (string) file_get_contents("$site/sitemap.xml");
ok(str_contains($sm2, '/posts/hello-world.html') && !str_contains($sm2, '/' . $other['slug'] . '.html'), 'route sitemap: posts in, archived out');
ok(substr_count($sm2, '<url>') === substr_count($sm, '<url>'), 'route sitemap matches host sitemap entries');
$html = (string) file_get_contents("$site/posts/hello-world.html");
ok(str_contains($html, 'Hello World'), 'post html has title');
ok(PluginHooks::errors() === [], 'no hook errors at end');
echo $fail ? "$fail failed\n" : "all passed\n";
exit($fail ? 1 : 0);
