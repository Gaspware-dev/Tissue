<?php

declare(strict_types=1);

/**
 * HTML the CMS writes into post pages for things that happen outside the site: share buttons,
 * a comments section, webmentions, a newsletter sign-up, and the Plausible script. Everything
 * is plain markup. The comment form is the one exception that needs Sneeze running to take new
 * comments; comments already published stay on the page without it.
 */
final class CmsOutside
{
    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Plain share links (no scripts, no tracking). The Mastodon link needs the reader's own
     * instance, so it goes through a small prompt-free form: the instance configured for the
     * site, or the generic share page of mastodon.social when none is set.
     *
     * @param list<string> $services mastodon, bluesky, email, linkedin, copy
     */
    public static function shareButtons(string $url, string $title, array $services, string $label = 'Share', string $mastodonHost = ''): string
    {
        $text = rawurlencode($title . ' ' . $url);
        $links = [];
        foreach ($services as $service) {
            switch ($service) {
                case 'mastodon':
                    $host = preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $mastodonHost) === 1 ? $mastodonHost : 'mastodon.social';
                    $links[] = ['Mastodon', 'https://' . $host . '/share?text=' . $text];
                    break;
                case 'bluesky':
                    $links[] = ['Bluesky', 'https://bsky.app/intent/compose?text=' . $text];
                    break;
                case 'linkedin':
                    $links[] = ['LinkedIn', 'https://www.linkedin.com/sharing/share-offsite/?url=' . rawurlencode($url)];
                    break;
                case 'email':
                    $links[] = ['Email', 'mailto:?subject=' . rawurlencode($title) . '&body=' . rawurlencode($url)];
                    break;
            }
        }
        if ($links === []) {
            return '';
        }
        $out = '<nav class="cms-share" aria-label="' . self::esc($label) . '"><span class="cms-share-label">' . self::esc($label) . '</span>';
        foreach ($links as [$name, $href]) {
            $out .= ' <a href="' . self::esc($href) . '" rel="noopener" target="_blank">' . self::esc($name) . '</a>';
        }
        return $out . '</nav>';
    }

    /**
     * Approved comments, oldest first, and the form for a new one.
     *
     * @param list<array{name: string, text: string, at: string, url?: string}> $comments
     */
    public static function comments(array $comments, string $formAction, string $postKey, array $labels = []): string
    {
        $labels += ['heading' => 'Comments', 'name' => 'Name', 'comment' => 'Comment', 'send' => 'Send comment', 'thanks' => 'Thanks. Your comment will show up once it has been approved.', 'error' => 'The comment could not be sent.'];
        $out = '<section class="cms-comments"><h2 class="cms-comments-title">' . self::esc($labels['heading']) . ($comments !== [] ? ' (' . count($comments) . ')' : '') . '</h2>';
        foreach ($comments as $comment) {
            $out .= '<article class="cms-comment"><p class="cms-comment-meta"><strong>' . self::esc($comment['name']) . '</strong> <time>' . self::esc(substr($comment['at'], 0, 10)) . '</time></p>'
                . '<p>' . nl2br(self::esc($comment['text'])) . '</p></article>';
        }
        if ($formAction !== '') {
            $out .= '<form class="cms-comment-form" method="post" action="' . self::esc($formAction) . '">'
                . '<input type="hidden" name="form_id" value="cms-comment">'
                . '<input type="hidden" name="post" value="' . self::esc($postKey) . '">'
                . '<p style="position:absolute;left:-9999px" aria-hidden="true"><input type="text" name="website" tabindex="-1" autocomplete="off"></p>'
                . '<p><label>' . self::esc($labels['name']) . '<br><input type="text" name="name" maxlength="80" required></label></p>'
                . '<p><label>' . self::esc($labels['comment']) . '<br><textarea name="comment" rows="4" maxlength="2000" required></textarea></label></p>'
                . '<p><button type="submit">' . self::esc($labels['send']) . '</button></p>'
                . '<p class="cms-comment-note" role="status" hidden></p></form>'
                . '<script>(function(){var f=document.currentScript.previousElementSibling;if(!f)return;'
                . 'f.addEventListener("submit",function(e){e.preventDefault();var n=f.querySelector(".cms-comment-note");'
                . 'fetch(f.action,{method:"POST",body:new FormData(f)}).then(function(r){if(!r.ok)throw 0;f.reset();n.textContent=' . json_encode($labels['thanks'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';n.hidden=false})'
                . '.catch(function(){n.textContent=' . json_encode($labels['error'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';n.hidden=false})})})();</script>';
        }
        return $out . '</section>';
    }

    /** @param list<array{author: string, url: string, type: string, text: string, at: string}> $mentions */
    public static function mentions(array $mentions, string $heading = 'Mentions'): string
    {
        if ($mentions === []) {
            return '';
        }
        $out = '<section class="cms-mentions"><h2>' . self::esc($heading) . ' (' . count($mentions) . ')</h2><ul>';
        foreach ($mentions as $mention) {
            $verb = ['like-of' => 'liked this', 'repost-of' => 'shared this', 'bookmark-of' => 'bookmarked this', 'in-reply-to' => 'replied', 'mention-of' => 'mentioned this'][$mention['type']] ?? 'mentioned this';
            $name = $mention['author'] !== '' ? $mention['author'] : (string) parse_url($mention['url'], PHP_URL_HOST);
            $out .= '<li><a href="' . self::esc($mention['url']) . '" rel="noopener ugc nofollow">' . self::esc($name) . '</a> ' . self::esc($verb)
                . ($mention['text'] !== '' ? ': ' . self::esc(mb_substr($mention['text'], 0, 240)) : '') . '</li>';
        }
        return $out . '</ul></section>';
    }

    /** A sign-up form that posts to Buttondown's public embed endpoint, so it needs nothing from Sneeze. */
    public static function newsletterForm(string $username, string $heading = 'Get new posts by email', string $button = 'Subscribe'): string
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,60}$/', $username) !== 1) {
            return '';
        }
        return '<form class="cms-newsletter" method="post" target="_blank" action="https://buttondown.com/api/emails/embed-subscribe/' . self::esc($username) . '">'
            . '<p class="cms-newsletter-title">' . self::esc($heading) . '</p>'
            . '<p><input type="email" name="email" placeholder="you@example.com" aria-label="Email" required> <button type="submit">' . self::esc($button) . '</button></p></form>';
    }

    /** The Plausible script for every page, from the host and site the admin chose. */
    public static function plausibleScript(string $host, string $domain): string
    {
        if (preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $host) !== 1 || preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $domain) !== 1) {
            return '';
        }
        return '<script defer data-domain="' . self::esc($domain) . '" src="https://' . self::esc($host) . '/js/script.js"></script>';
    }

    /** CSS for what this class writes, added once next to the first use. */
    public static function css(): string
    {
        return '.cms-share{margin:2rem 0;display:flex;flex-wrap:wrap;gap:.75rem;align-items:center}'
            . '.cms-share-label{font-weight:600}'
            . '.cms-comments,.cms-mentions{margin-top:3rem}.cms-comment{padding:.75rem 0;border-top:1px solid rgba(127,127,127,.25)}'
            . '.cms-comment-meta{margin:0 0 .25rem;opacity:.8}.cms-comment-form input[type=text],.cms-comment-form textarea{width:100%;max-width:32rem}'
            . '.cms-newsletter{margin:2rem 0;padding:1rem 1.25rem;border:1px solid rgba(127,127,127,.3);border-radius:.5rem}'
            . '.cms-newsletter-title{margin:0 0 .5rem;font-weight:600}';
    }

    /**
     * A Mastodon status for a post: title, address and up to four tags, within 500 characters.
     *
     * @param list<string> $tags
     */
    public static function statusText(string $title, string $url, array $tags, int $limit = 500): string
    {
        $hashtags = [];
        foreach (array_slice($tags, 0, 4) as $tag) {
            $word = preg_replace('/[^\p{L}\p{N}]+/u', '', $tag) ?? '';
            if ($word !== '') {
                $hashtags[] = '#' . $word;
            }
        }
        $tail = "\n\n" . $url . ($hashtags !== [] ? "\n\n" . implode(' ', $hashtags) : '');
        $room = max(20, $limit - mb_strlen($tail));
        $title = mb_strlen($title) > $room ? mb_substr($title, 0, $room - 1) . '…' : $title;
        return $title . $tail;
    }

    /**
     * What Bluesky's createRecord needs for a post: text (300 characters at most) with the
     * address as a link facet, measured in UTF-8 bytes as the protocol wants.
     *
     * @return array{text: string, facets: list<array<string, mixed>>}
     */
    public static function blueskyRecord(string $title, string $url): array
    {
        $room = max(20, 300 - mb_strlen($url) - 2);
        $title = mb_strlen($title) > $room ? mb_substr($title, 0, $room - 1) . '…' : $title;
        $text = $title . "\n" . $url;
        $start = strlen($title) + 1;
        return [
            'text' => $text,
            'facets' => [[
                'index' => ['byteStart' => $start, 'byteEnd' => $start + strlen($url)],
                'features' => [['$type' => 'app.bsky.richtext.facet#link', 'uri' => $url]],
            ]],
        ];
    }
}
