<?php

declare(strict_types=1);

/**
 * CommonMark subset used by the CMS plugin. Named so it cannot collide with a host class.
 * Headings, paragraphs, emphasis, strong, links, images, inline code, fenced code, lists, blockquote, and hr.
 */
class CmsMarkdown
{
    public static function toHtml(string $markdown): string
    {
        $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
        $markdown = str_replace("\t", '    ', $markdown);
        $lines = explode("\n", $markdown);
        $html = [];
        $i = 0;
        $n = count($lines);

        while ($i < $n) {
            $line = $lines[$i];
            $trim = trim($line);

            if ($trim === '') {
                $i++;
                continue;
            }

            if (preg_match('/^(-{3,}|\*{3,}|_{3,})$/', $trim)) {
                $html[] = '<hr>';
                $i++;
                continue;
            }

            if (preg_match('/^(#{1,6})\s+(.+)$/', $trim, $m)) {
                $level = strlen($m[1]);
                $html[] = '<h' . $level . '>' . self::inline($m[2]) . '</h' . $level . '>';
                $i++;
                continue;
            }

            if (preg_match('/^>\s?(.*)$/', $line, $m)) {
                $quote = [];
                while ($i < $n && preg_match('/^>\s?(.*)$/', $lines[$i], $qm)) {
                    $quote[] = $qm[1];
                    $i++;
                }
                $inner = self::toHtml(implode("\n", $quote));
                $html[] = '<blockquote>' . $inner . '</blockquote>';
                continue;
            }

            if (preg_match('/^```/', $trim)) {
                $lang = trim(substr($trim, 3));
                $code = [];
                $i++;
                while ($i < $n && !preg_match('/^```/', trim($lines[$i]))) {
                    $code[] = $lines[$i];
                    $i++;
                }
                if ($i < $n) {
                    $i++;
                }
                $attr = $lang !== '' ? ' class="language-' . self::escape($lang) . '"' : '';
                $html[] = '<pre><code' . $attr . '>' . self::escape(implode("\n", $code)) . '</code></pre>';
                continue;
            }

            if (preg_match('/^([-*+])\s+(.+)$/', $trim) || preg_match('/^\d+\.\s+(.+)$/', $trim)) {
                $ordered = (bool) preg_match('/^\d+\.\s+/', $trim);
                $tag = $ordered ? 'ol' : 'ul';
                $items = [];
                while ($i < $n) {
                    $t = trim($lines[$i]);
                    if ($ordered && preg_match('/^\d+\.\s+(.+)$/', $t, $im)) {
                        $items[] = $im[1];
                        $i++;
                        continue;
                    }
                    if (!$ordered && preg_match('/^[-*+]\s+(.+)$/', $t, $im)) {
                        $items[] = $im[1];
                        $i++;
                        continue;
                    }
                    break;
                }
                $lis = array_map(static fn (string $item): string => '<li>' . self::inline($item) . '</li>', $items);
                $html[] = '<' . $tag . '>' . implode('', $lis) . '</' . $tag . '>';
                continue;
            }

            $para = [$trim];
            $i++;
            while ($i < $n) {
                $next = trim($lines[$i]);
                if ($next === ''
                    || preg_match('/^(#{1,6})\s+/', $next)
                    || preg_match('/^>\s?/', $lines[$i])
                    || preg_match('/^```/', $next)
                    || preg_match('/^([-*+])\s+/', $next)
                    || preg_match('/^\d+\.\s+/', $next)
                    || preg_match('/^(-{3,}|\*{3,}|_{3,})$/', $next)
                ) {
                    break;
                }
                $para[] = $next;
                $i++;
            }
            $html[] = '<p>' . self::inline(implode(' ', $para)) . '</p>';
        }

        return implode("\n", $html);
    }

    private static function inline(string $text): string
    {
        $text = self::escape($text);
        $codes = [];
        $text = preg_replace_callback('/`([^`]+)`/', static function (array $match) use (&$codes): string {
            $codes[] = '<code>' . $match[1] . '</code>';
            return "\x1E" . (count($codes) - 1) . "\x1E";
        }, $text) ?? $text;
        // Images and link targets are set aside so emphasis rules never touch a URL.
        $keep = static function (string $html) use (&$codes): string {
            $codes[] = $html;
            return "\x1E" . (count($codes) - 1) . "\x1E";
        };
        $text = preg_replace_callback(
            '/!\[([^\]]*)\]\(([^)\s]+)(?:\s+&quot;([^&]*)&quot;)?\)/',
            static fn (array $m): string => $keep('<img src="' . $m[2] . '" alt="' . $m[1] . '"'
                . (($m[3] ?? '') !== '' ? ' title="' . $m[3] . '"' : '') . ' loading="lazy">'),
            $text
        ) ?? $text;
        $text = preg_replace_callback(
            '/\[([^\]]+)\]\(([^)\s]+)(?:\s+&quot;([^&]*)&quot;)?\)/',
            static fn (array $m): string => '<a href="' . $keep($m[2]) . '">' . $m[1] . '</a>',
            $text
        ) ?? $text;
        $text = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $text) ?? $text;
        // Underscores inside words (snake_case, file_names) are not emphasis.
        $text = preg_replace('/(?<![\p{L}\p{N}_])__([^_]+)__(?![\p{L}\p{N}_])/u', '<strong>$1</strong>', $text) ?? $text;
        $text = preg_replace('/\*([^*]+)\*/', '<em>$1</em>', $text) ?? $text;
        $text = preg_replace('/(?<![\p{L}\p{N}_])_([^_]+)_(?![\p{L}\p{N}_])/u', '<em>$1</em>', $text) ?? $text;
        for ($index = count($codes) - 1; $index >= 0; $index--) {
            $text = str_replace("\x1E" . $index . "\x1E", $codes[$index], $text);
        }

        return $text;
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
