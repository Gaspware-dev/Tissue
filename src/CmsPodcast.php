<?php

declare(strict_types=1);

/**
 * The podcast feed: an RSS 2.0 file with the iTunes tags podcast apps read. Posts with an audio
 * file are the episodes. The feed is a plain static file (podcast.xml).
 */
final class CmsPodcast
{
    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** audio/mpeg for .mp3 and so on, from the file name. */
    public static function mimeFor(string $path): string
    {
        return match (strtolower(pathinfo(parse_url($path, PHP_URL_PATH) ?: $path, PATHINFO_EXTENSION))) {
            'm4a', 'mp4' => 'audio/mp4',
            'ogg', 'oga', 'opus' => 'audio/ogg',
            'wav' => 'audio/wav',
            'aac' => 'audio/aac',
            default => 'audio/mpeg',
        };
    }

    /** "75" (minutes), "1:15" or "01:15:00" as HH:MM:SS, or '' when it is not a duration. */
    public static function duration(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^\d{1,4}$/', $value) === 1) {
            return sprintf('%02d:%02d:00', intdiv((int) $value, 60), (int) $value % 60);
        }
        if (preg_match('/^(\d{1,3}):([0-5]\d)(?::([0-5]\d))?$/', $value, $m) === 1) {
            return isset($m[3]) ? sprintf('%02d:%s:%s', (int) $m[1], $m[2], $m[3]) : sprintf('00:%02d:%s', (int) $m[1], $m[2]);
        }
        return '';
    }

    /**
     * @param array<string, string> $show title, description, author, email, image, category, language, link, url
     * @param list<array{title: string, link: string, description: string, date: string, audio: string, bytes: int, duration: string, episode: int}> $episodes newest first
     */
    public static function feed(array $show, array $episodes): string
    {
        $e = static fn(string $v): string => self::esc($v);
        $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<rss version="2.0" xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd" xmlns:atom="http://www.w3.org/2005/Atom">' . "\n<channel>\n"
            . '<title>' . $e($show['title']) . "</title>\n<link>" . $e($show['link']) . "</link>\n"
            . '<description>' . $e($show['description'] !== '' ? $show['description'] : $show['title']) . "</description>\n"
            . '<language>' . $e($show['language'] ?: 'en') . "</language>\n"
            . '<atom:link href="' . $e($show['url']) . '" rel="self" type="application/rss+xml"/>' . "\n"
            . '<itunes:author>' . $e($show['author']) . "</itunes:author>\n";
        if ($show['email'] !== '') {
            $out .= '<itunes:owner><itunes:name>' . $e($show['author']) . '</itunes:name><itunes:email>' . $e($show['email']) . "</itunes:email></itunes:owner>\n";
        }
        if ($show['image'] !== '') {
            $out .= '<itunes:image href="' . $e($show['image']) . '"/>' . "\n";
        }
        if ($show['category'] !== '') {
            $out .= '<itunes:category text="' . $e($show['category']) . '"/>' . "\n";
        }
        $out .= "<itunes:explicit>false</itunes:explicit>\n";
        foreach ($episodes as $episode) {
            $stamp = strtotime($episode['date']);
            $out .= "<item>\n<title>" . $e($episode['title']) . "</title>\n<link>" . $e($episode['link']) . "</link>\n"
                . '<guid isPermaLink="true">' . $e($episode['link']) . "</guid>\n"
                . ($stamp !== false ? '<pubDate>' . gmdate('D, d M Y H:i:s', $stamp) . " +0000</pubDate>\n" : '')
                . '<description>' . $e($episode['description']) . "</description>\n"
                . '<enclosure url="' . $e($episode['audio']) . '" length="' . max(0, $episode['bytes']) . '" type="' . $e(self::mimeFor($episode['audio'])) . '"/>' . "\n"
                . ($episode['duration'] !== '' ? '<itunes:duration>' . $e($episode['duration']) . "</itunes:duration>\n" : '')
                . ($episode['episode'] > 0 ? '<itunes:episode>' . $episode['episode'] . "</itunes:episode>\n" : '')
                . "</item>\n";
        }
        return $out . "</channel>\n</rss>\n";
    }
}
