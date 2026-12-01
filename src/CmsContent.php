<?php

declare(strict_types=1);

/**
 * What the CMS adds to a post body when a page is built, and what it can tell the editor about
 * a body: heading anchors and a table of contents, callouts, footnotes, galleries, video embeds,
 * a reading progress bar, and the checks behind the editor's writing helpers.
 *
 * Everything written to the page is plain HTML, CSS and a few lines of inline script. Nothing
 * points at the studio or the plugin, so the site works with /sneeze/ deleted.
 */
final class CmsContent
{
    public const CALLOUTS = ['note', 'info', 'tip', 'warning', 'danger'];

    /**
     * @param array{anchors?: bool, toc?: string, toc_label?: string, toc_min?: int, progress?: bool, blocks?: bool} $options
     * @return array{html: string, toc: list<array{id: string, text: string, level: int, href: string}>}
     */
    public static function render(string $html, array $options = []): array
    {
        $options += ['anchors' => true, 'toc' => 'off', 'toc_label' => 'Contents', 'toc_min' => 3, 'progress' => false, 'blocks' => true];
        $toc = [];
        if (trim($html) !== '') {
            $dom = self::load($html);
            if ($dom !== null) {
                if ($options['blocks']) {
                    self::blocks($dom);
                }
                $toc = self::headings($dom, (bool) $options['anchors']);
                $html = self::save($dom);
            }
        }
        $out = $html;
        if ($options['toc'] !== 'off' && count($toc) >= max(1, (int) $options['toc_min'])) {
            $out = self::tocHtml($toc, (string) $options['toc_label']) . $out;
        }
        if ($options['progress']) {
            $out .= self::progressBar();
        }
        if (str_contains($out, 'cms-')) {
            $out = '<style>' . self::css() . '</style>' . $out;
        }
        return ['html' => $out, 'toc' => $toc];
    }

    private static function load(string $html): ?DOMDocument
    {
        if (!class_exists(DOMDocument::class)) {
            return null;
        }
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $ok = $dom->loadHTML('<?xml encoding="utf-8"?><div id="cms-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return $ok ? $dom : null;
    }

    private static function save(DOMDocument $dom): string
    {
        $root = $dom->getElementById('cms-root');
        if ($root === null) {
            return '';
        }
        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }
        return $out;
    }

    /** @return list<array{id: string, text: string, level: int, href: string}> */
    private static function headings(DOMDocument $dom, bool $anchors): array
    {
        $xpath = new DOMXPath($dom);
        $used = [];
        $toc = [];
        foreach ($xpath->query('//h2|//h3|//h4') ?: [] as $node) {
            /** @var DOMElement $node */
            $text = trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
            if ($text === '') {
                continue;
            }
            $id = trim($node->getAttribute('id'));
            if ($id === '') {
                $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(self::ascii($text))), '-') ?: 'section';
                $id = $base;
                for ($n = 2; isset($used[$id]); $n++) {
                    $id = $base . '-' . $n;
                }
                $node->setAttribute('id', $id);
            }
            $used[$id] = true;
            if ($anchors) {
                $link = $dom->createElement('a', '#');
                $link->setAttribute('class', 'cms-anchor');
                $link->setAttribute('href', '#' . $id);
                $link->setAttribute('aria-label', 'Link to this section');
                $node->appendChild($dom->createTextNode(' '));
                $node->appendChild($link);
            }
            $toc[] = ['id' => $id, 'text' => $text, 'level' => (int) substr($node->nodeName, 1), 'href' => '#' . $id];
        }
        return $toc;
    }

    private static function ascii(string $text): string
    {
        $text = strtr($text, ['æ' => 'ae', 'ø' => 'o', 'å' => 'a', 'Æ' => 'AE', 'Ø' => 'O', 'Å' => 'A', 'ß' => 'ss']);
        $converted = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) : false;
        return $converted === false ? $text : $converted;
    }

    /** @param list<array{id: string, text: string, level: int, href: string}> $toc */
    private static function tocHtml(array $toc, string $label): string
    {
        $out = '<nav class="cms-toc" aria-label="' . htmlspecialchars($label, ENT_QUOTES) . '">';
        if ($label !== '') {
            $out .= '<p class="cms-toc-title">' . htmlspecialchars($label, ENT_QUOTES) . '</p>';
        }
        $out .= '<ol>';
        foreach ($toc as $item) {
            $out .= '<li class="cms-toc-' . $item['level'] . '"><a href="' . htmlspecialchars($item['href'], ENT_QUOTES) . '">'
                . htmlspecialchars($item['text'], ENT_QUOTES) . '</a></li>';
        }
        return $out . '</ol></nav>';
    }

    /** Callouts, footnotes, galleries and video embeds, written in the editor as plain paragraphs. */
    private static function blocks(DOMDocument $dom): void
    {
        $xpath = new DOMXPath($dom);
        $root = $dom->getElementById('cms-root');
        if ($root === null) {
            return;
        }

        // Callouts: a paragraph that starts with [!note], [!tip], [!warning] ...
        foreach (iterator_to_array($xpath->query('//p') ?: []) as $p) {
            /** @var DOMElement $p */
            if (!preg_match('/^\s*\[!(' . implode('|', self::CALLOUTS) . ')\]\s*/i', $p->textContent, $m)) {
                continue;
            }
            self::stripPrefix($p, $m[0]);
            $aside = $dom->createElement('aside');
            $aside->setAttribute('class', 'cms-callout cms-callout-' . strtolower($m[1]));
            $aside->setAttribute('role', 'note');
            $p->parentNode?->replaceChild($aside, $p);
            $aside->appendChild($p);
        }

        // Embeds: a paragraph that holds only a YouTube or Vimeo address.
        foreach (iterator_to_array($xpath->query('//p') ?: []) as $p) {
            $url = trim($p->textContent);
            $src = self::embedUrl($url);
            if ($src === null || !self::onlyLink($p, $url)) {
                continue;
            }
            $wrap = $dom->createElement('div');
            $wrap->setAttribute('class', 'cms-embed');
            $frame = $dom->createElement('iframe');
            $frame->setAttribute('src', $src);
            $frame->setAttribute('loading', 'lazy');
            $frame->setAttribute('allowfullscreen', '');
            $frame->setAttribute('title', 'Embedded video');
            $wrap->appendChild($frame);
            $p->parentNode?->replaceChild($wrap, $p);
        }

        // Galleries: a paragraph that holds two or more images and no text.
        foreach (iterator_to_array($xpath->query('//p[count(.//img) >= 2]') ?: []) as $p) {
            if (trim($p->textContent) !== '') {
                continue;
            }
            $div = $dom->createElement('div');
            $div->setAttribute('class', 'cms-gallery');
            while ($p->firstChild !== null) {
                $div->appendChild($p->firstChild);
            }
            $p->parentNode?->replaceChild($div, $p);
        }

        // Footnotes: "[^1]: text" paragraphs become a list at the end; "[^1]" becomes a link.
        $notes = [];
        foreach (iterator_to_array($xpath->query('//p') ?: []) as $p) {
            if (preg_match('/^\s*\[\^([A-Za-z0-9_-]+)\]:\s*(.*)$/su', $p->textContent, $m)) {
                $notes[$m[1]] = trim($m[2]);
                $p->parentNode?->removeChild($p);
            }
        }
        if ($notes !== []) {
            $order = [];
            foreach (iterator_to_array($xpath->query('//text()[contains(., "[^")]') ?: []) as $text) {
                /** @var DOMText $text */
                $value = $text->nodeValue ?? '';
                if (!preg_match_all('/\[\^([A-Za-z0-9_-]+)\]/', $value, $found, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                $parent = $text->parentNode;
                $cursor = 0;
                foreach ($found[0] as $i => [$token, $at]) {
                    $key = $found[1][$i][0];
                    if (!isset($notes[$key])) {
                        continue;
                    }
                    if (!isset($order[$key])) {
                        $order[$key] = count($order) + 1;
                    }
                    $parent?->insertBefore($dom->createTextNode(substr($value, $cursor, $at - $cursor)), $text);
                    $sup = $dom->createElement('sup');
                    $sup->setAttribute('id', 'fnref-' . $key);
                    $a = $dom->createElement('a', (string) $order[$key]);
                    $a->setAttribute('href', '#fn-' . $key);
                    $sup->appendChild($a);
                    $parent?->insertBefore($sup, $text);
                    $cursor = $at + strlen($token);
                }
                $text->nodeValue = substr($value, $cursor);
            }
            if ($order !== []) {
                $section = $dom->createElement('section');
                $section->setAttribute('class', 'cms-footnotes');
                $list = $dom->createElement('ol');
                foreach ($order as $key => $n) {
                    $li = $dom->createElement('li');
                    $li->setAttribute('id', 'fn-' . $key);
                    $li->appendChild($dom->createTextNode($notes[$key] . ' '));
                    $back = $dom->createElement('a', '↩');
                    $back->setAttribute('href', '#fnref-' . $key);
                    $back->setAttribute('aria-label', 'Back to the text');
                    $li->appendChild($back);
                    $list->appendChild($li);
                }
                $section->appendChild($list);
                $root->appendChild($section);
            }
        }
    }

    private static function stripPrefix(DOMElement $p, string $prefix): void
    {
        $first = $p->firstChild;
        while ($first !== null && !($first instanceof DOMText)) {
            $first = $first->firstChild;
        }
        if ($first instanceof DOMText) {
            $first->nodeValue = preg_replace('/^\s*\[![a-z]+\]\s*/i', '', $first->nodeValue ?? '');
        }
    }

    private static function onlyLink(DOMElement $p, string $url): bool
    {
        return preg_match('#^https?://\S+$#', $url) === 1;
    }

    public static function embedUrl(string $url): ?string
    {
        if (preg_match('#^https?://(?:www\.)?(?:youtube\.com/watch\?(?:[^\s]*&)?v=|youtu\.be/|youtube\.com/shorts/)([A-Za-z0-9_-]{6,15})#', $url, $m)) {
            return 'https://www.youtube-nocookie.com/embed/' . $m[1];
        }
        if (preg_match('#^https?://(?:www\.)?vimeo\.com/(\d{5,12})#', $url, $m)) {
            return 'https://player.vimeo.com/video/' . $m[1];
        }
        return null;
    }

    private static function progressBar(): string
    {
        return '<div class="cms-progress" aria-hidden="true"><div class="cms-progress-bar"></div></div>'
            . '<script>(function(){var b=document.querySelector(".cms-progress-bar");if(!b)return;'
            . 'var f=function(){var h=document.documentElement,m=h.scrollHeight-h.clientHeight;'
            . 'b.style.width=(m>0?Math.min(100,h.scrollTop/m*100):0)+"%"};'
            . 'addEventListener("scroll",f,{passive:true});addEventListener("resize",f);f()})();</script>';
    }

    /**
     * The body behind a password: AES-256-GCM with a PBKDF2 key, opened in the visitor's browser
     * (Web Crypto) by a few lines of inline script. The page holds only the encrypted text, so it
     * needs nothing from the studio. Modest protection: anyone with the password, or the time to
     * guess it, can read the text, and it works on https and localhost only.
     */
    public static function protect(string $html, string $password, string $label = 'This post is protected. Enter the password to read it.'): string
    {
        $iterations = 200000;
        $salt = random_bytes(16);
        $iv = random_bytes(12);
        $key = hash_pbkdf2('sha256', $password, $salt, $iterations, 32, true);
        $tag = '';
        $cipher = openssl_encrypt($html, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($cipher === false) {
            return '<p>' . htmlspecialchars($label, ENT_QUOTES) . '</p>';
        }
        $data = base64_encode($salt) . '.' . base64_encode($iv) . '.' . base64_encode($cipher . $tag);
        return '<div class="cms-locked" data-cms-locked="' . $data . '" data-iterations="' . $iterations . '">'
            . '<form class="cms-locked-form"><p>' . htmlspecialchars($label, ENT_QUOTES) . '</p>'
            . '<input type="password" name="password" autocomplete="off" aria-label="Password" required> '
            . '<button type="submit">Read</button><p class="cms-locked-error" role="alert" hidden>That password did not work.</p></form></div>'
            . '<script>(function(){var box=document.currentScript.previousElementSibling;if(!box)return;'
            . 'var form=box.querySelector("form"),err=box.querySelector(".cms-locked-error");'
            . 'var b=function(s){return Uint8Array.from(atob(s),function(c){return c.charCodeAt(0)})};'
            . 'form.addEventListener("submit",function(e){e.preventDefault();err.hidden=true;'
            . 'if(!window.crypto||!crypto.subtle){err.textContent="This needs a secure (https) connection.";err.hidden=false;return}'
            . 'var p=box.dataset.cmsLocked.split("."),enc=new TextEncoder();'
            . 'crypto.subtle.importKey("raw",enc.encode(form.password.value),"PBKDF2",false,["deriveKey"]).then(function(k){'
            . 'return crypto.subtle.deriveKey({name:"PBKDF2",salt:b(p[0]),iterations:+box.dataset.iterations,hash:"SHA-256"},k,{name:"AES-GCM",length:256},false,["decrypt"])})'
            . '.then(function(k){return crypto.subtle.decrypt({name:"AES-GCM",iv:b(p[1])},k,b(p[2]))})'
            . '.then(function(t){var d=document.createElement("div");d.innerHTML=new TextDecoder().decode(t);box.replaceWith(d)})'
            . '.catch(function(){err.textContent="That password did not work.";err.hidden=false})})})();</script>';
    }

    /** Styles for everything render() writes, added to the Post template's CSS. */
    public static function css(): string
    {
        return <<<'CSS'
.cms-anchor{margin-left:.35em;opacity:0;text-decoration:none;font-weight:400}
h2:hover>.cms-anchor,h3:hover>.cms-anchor,h4:hover>.cms-anchor,.cms-anchor:focus{opacity:.6}
.cms-toc{margin:0 0 2rem;padding:1rem 1.25rem;border:1px solid rgba(127,127,127,.3);border-radius:.5rem}
.cms-toc-title{margin:0 0 .5rem;font-weight:600}
.cms-toc ol{margin:0;padding-left:1.25rem}
.cms-toc .cms-toc-3{margin-left:1rem}.cms-toc .cms-toc-4{margin-left:2rem}
.cms-callout{margin:1.5rem 0;padding:.75rem 1rem;border-left:4px solid #3b82f6;background:rgba(59,130,246,.08);border-radius:.25rem}
.cms-callout p{margin:0}
.cms-callout-tip{border-color:#16a34a;background:rgba(22,163,74,.08)}
.cms-callout-warning{border-color:#d97706;background:rgba(217,119,6,.1)}
.cms-callout-danger{border-color:#dc2626;background:rgba(220,38,38,.08)}
.cms-embed{position:relative;aspect-ratio:16/9;margin:1.5rem 0}
.cms-embed iframe{position:absolute;inset:0;width:100%;height:100%;border:0}
.cms-gallery{display:grid;grid-template-columns:repeat(auto-fit,minmax(10rem,1fr));gap:.5rem;margin:1.5rem 0}
.cms-gallery img{width:100%;height:100%;object-fit:cover}
.cms-footnotes{margin-top:2rem;padding-top:1rem;border-top:1px solid rgba(127,127,127,.3);font-size:.9em}
.cms-locked-form{margin:2rem 0;padding:1rem 1.25rem;border:1px solid rgba(127,127,127,.3);border-radius:.5rem}
.cms-locked-error{color:#b91c1c;margin:.5rem 0 0}
.cms-progress{position:fixed;top:0;left:0;right:0;height:3px;z-index:50}
.cms-progress-bar{height:100%;width:0;background:currentColor;opacity:.7}
CSS;
    }

    /** A body as Markdown, for export. Handles what the post editor produces. */
    public static function toMarkdown(string $html): string
    {
        $dom = trim($html) === '' ? null : self::load($html);
        $root = $dom?->getElementById('cms-root');
        if ($root === null) {
            return '';
        }
        $out = self::mdChildren($root, 0);
        return trim((string) preg_replace("/\n{3,}/", "\n\n", $out)) . "\n";
    }

    private static function mdChildren(DOMNode $node, int $depth, string $listKind = ''): string
    {
        $out = '';
        $n = 0;
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $out .= preg_replace('/\s+/u', ' ', $child->nodeValue ?? '');
                continue;
            }
            if (!($child instanceof DOMElement)) {
                continue;
            }
            $inner = static fn(): string => self::mdChildren($child, $depth);
            switch (strtolower($child->nodeName)) {
                case 'h1': case 'h2': case 'h3': case 'h4': case 'h5': case 'h6':
                    $out .= "\n\n" . str_repeat('#', (int) substr($child->nodeName, 1)) . ' ' . trim($inner()) . "\n\n";
                    break;
                case 'p':
                    $out .= "\n\n" . trim($inner()) . "\n\n";
                    break;
                case 'br':
                    $out .= "  \n";
                    break;
                case 'hr':
                    $out .= "\n\n---\n\n";
                    break;
                case 'strong': case 'b':
                    $out .= '**' . trim($inner()) . '**';
                    break;
                case 'em': case 'i':
                    $out .= '*' . trim($inner()) . '*';
                    break;
                case 'code':
                    $out .= '`' . $child->textContent . '`';
                    break;
                case 'pre':
                    $out .= "\n\n```\n" . rtrim($child->textContent) . "\n```\n\n";
                    break;
                case 'a':
                    $out .= '[' . trim($inner()) . '](' . $child->getAttribute('href') . ')';
                    break;
                case 'img':
                    $out .= '![' . $child->getAttribute('alt') . '](' . $child->getAttribute('src') . ')';
                    break;
                case 'blockquote':
                    $quoted = preg_replace('/^/m', '> ', trim(self::mdChildren($child, $depth)));
                    $out .= "\n\n" . $quoted . "\n\n";
                    break;
                case 'ul': case 'ol':
                    $out .= "\n" . self::mdChildren($child, $depth + 1, strtolower($child->nodeName)) . "\n";
                    break;
                case 'li':
                    $n++;
                    $mark = $listKind === 'ol' ? $n . '.' : '-';
                    $out .= "\n" . str_repeat('  ', max(0, $depth - 1)) . $mark . ' ' . trim(self::mdChildren($child, $depth));
                    break;
                default:
                    $out .= self::mdChildren($child, $depth);
            }
        }
        return $out;
    }

    /**
     * Whether an address answers. Only public http(s) hosts are asked (never the server's own
     * network), with a short timeout.
     *
     * @return array{url: string, ok: bool, status: int, note: string}
     */
    public static function checkLink(string $url): array
    {
        $result = ['url' => $url, 'ok' => false, 'status' => 0, 'note' => ''];
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            $result['note'] = 'Not checked';
            return $result;
        }
        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : (string) gethostbyname($host);
        if ($ip === $host && !filter_var($host, FILTER_VALIDATE_IP) || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            $result['note'] = 'Host not found or not public';
            return $result;
        }
        foreach (['HEAD', 'GET'] as $method) {
            $context = stream_context_create(['http' => ['method' => $method, 'timeout' => 5, 'follow_location' => 0, 'ignore_errors' => true, 'header' => "User-Agent: Mozilla/5.0 (link check)\r\n"]]);
            $handle = @fopen($url, 'r', false, $context);
            $status = 0;
            if ($handle !== false) {
                $meta = stream_get_meta_data($handle);
                foreach ((array) ($meta['wrapper_data'] ?? []) as $line) {
                    if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                        $status = (int) $m[1];
                    }
                }
                fclose($handle);
            }
            if ($status > 0 && ($status < 400 || $method === 'GET')) {
                $result['status'] = $status;
                $result['ok'] = $status < 400;
                return $result;
            }
        }
        $result['note'] = 'No answer';
        return $result;
    }

    /**
     * What the editor's writing helpers show for a body.
     *
     * @param array<string, mixed> $post title, excerpt, seo_title, seo_description, featured_image, tags, categories
     * @return array<string, mixed>
     */
    public static function analyze(string $html, array $post = []): array
    {
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace('#<(script|style)\b.*?</\1>#si', ' ', str_replace(['</p>', '</li>', '<br>', '<br/>', '</h2>', '</h3>'], ' ', $html)) ?? $html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
        $words = $text === '' ? 0 : count(preg_split('/\s+/u', $text) ?: []);
        $sentences = max(1, preg_match_all('/[.!?]+(\s|$)/u', $text . ' '));
        $syllables = 0;
        foreach (preg_split('/\s+/u', $text) ?: [] as $word) {
            $syllables += self::syllables($word);
        }
        $flesch = $words === 0 ? 0.0 : 206.835 - 1.015 * ($words / $sentences) - 84.6 * ($syllables / $words);
        $flesch = round(max(0, min(100, $flesch)), 1);

        $images = [];
        $links = [];
        $headings = [];
        $dom = trim($html) === '' ? null : self::load($html);
        if ($dom !== null) {
            $xpath = new DOMXPath($dom);
            foreach ($xpath->query('//img') ?: [] as $img) {
                /** @var DOMElement $img */
                $images[] = ['src' => $img->getAttribute('src'), 'alt' => trim($img->getAttribute('alt'))];
            }
            foreach ($xpath->query('//a[@href]') ?: [] as $a) {
                /** @var DOMElement $a */
                $links[] = $a->getAttribute('href');
            }
            foreach ($xpath->query('//h1|//h2|//h3|//h4') ?: [] as $h) {
                $headings[] = ['level' => (int) substr($h->nodeName, 1), 'text' => trim($h->textContent)];
            }
        }
        $missingAlt = array_values(array_filter($images, static fn(array $i): bool => $i['alt'] === ''));

        $title = trim((string) ($post['seo_title'] ?? '')) ?: trim((string) ($post['title'] ?? ''));
        $description = trim((string) ($post['seo_description'] ?? '')) ?: trim((string) ($post['excerpt'] ?? ''));
        $titleLen = mb_strlen($title);
        $descLen = mb_strlen($description);
        $checks = [
            self::check('title_length', $titleLen >= 20 && $titleLen <= 60, 'Title is ' . $titleLen . ' characters (20–60 reads well in search results)'),
            self::check('description_length', $descLen >= 70 && $descLen <= 160, 'Description is ' . $descLen . ' characters (70–160 is best)'),
            self::check('featured_image', trim((string) ($post['featured_image'] ?? '')) !== '', 'A featured image is set'),
            self::check('alt_text', $missingAlt === [], $missingAlt === [] ? 'Every image has alt text' : count($missingAlt) . ' image(s) have no alt text'),
            self::check('length', $words >= 300, $words . ' words (300 or more is good for search)'),
            self::check('headings', $words < 600 || count(array_filter($headings, static fn(array $h): bool => $h['level'] >= 2)) >= 1, 'Longer posts have subheadings'),
            self::check('tags', CmsStore::stringList($post['tags'] ?? []) !== [] || CmsStore::stringList($post['categories'] ?? []) !== [], 'At least one tag or category'),
            self::check('links', $links !== [], 'The text links somewhere'),
        ];
        return [
            'words' => $words,
            'characters' => mb_strlen($text),
            'sentences' => $sentences,
            'reading_minutes' => max(1, (int) ceil($words / 220)),
            'readability' => ['score' => $flesch, 'label' => self::readabilityLabel($flesch)],
            'images' => $images,
            'missing_alt' => $missingAlt,
            'links' => array_values(array_unique($links)),
            'headings' => $headings,
            'seo' => ['checks' => $checks, 'passed' => count(array_filter($checks, static fn(array $c): bool => $c['ok'])), 'total' => count($checks)],
        ];
    }

    /** @return array{id: string, ok: bool, message: string} */
    private static function check(string $id, bool $ok, string $message): array
    {
        return ['id' => $id, 'ok' => $ok, 'message' => $message];
    }

    private static function syllables(string $word): int
    {
        $word = strtolower(preg_replace('/[^a-zæøåéèöäü]/iu', '', $word) ?? '');
        if ($word === '') {
            return 0;
        }
        $count = preg_match_all('/[aeiouyæøåéèöäü]+/u', $word);
        if (str_ends_with($word, 'e') && $count > 1) {
            $count--;
        }
        return max(1, (int) $count);
    }

    private static function readabilityLabel(float $score): string
    {
        return match (true) {
            $score >= 80 => 'Easy',
            $score >= 60 => 'Plain',
            $score >= 40 => 'Fairly hard',
            default => 'Hard',
        };
    }
}
