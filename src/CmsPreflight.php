<?php

declare(strict_types=1);

/**
 * Pure helpers for Sneeze's "page ready" and privacy hooks (preflight.documents,
 * preflight.findings, privacy.disclosures). Plugin.php gathers the data; this class shapes it.
 */
final class CmsPreflight
{
    public const FINDING_GROUPS = ['links', 'alt', 'a11y', 'seo', 'privacy'];
    public const DISCLOSURE_CATEGORIES = ['necessary', 'preferences', 'statistics', 'marketing', 'embed', 'form', 'other'];

    /**
     * Append a generated document, `{title, slug, html}`, to a preflight.documents value.
     * Empty HTML is skipped. A value that is not a list is returned untouched.
     *
     * @param mixed $value
     * @param list<array{title: string, slug: string, html: string}> $documents
     * @return mixed
     */
    public static function appendDocuments(mixed $value, array $documents): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        foreach ($documents as $doc) {
            if (trim($doc['html']) === '') {
                continue;
            }
            $value[] = ['title' => $doc['title'], 'slug' => $doc['slug'], 'html' => $doc['html']];
        }
        return $value;
    }

    /** Slug of a generated file path: "posts.html" becomes "posts", "posts/tag/a.html" "posts/tag/a". */
    public static function slugOfPath(string $path): string
    {
        return (string) preg_replace('/\.html$/', '', ltrim($path, '/'));
    }

    /**
     * Findings for published posts and the site feed.
     *
     * @param list<array<string, mixed>> $posts published posts
     * @return list<array{group: string, title: string, slug: string, detail: string}>
     */
    public static function findings(array $posts, bool $feedWritten): array
    {
        $out = [];
        foreach ($posts as $post) {
            $title = trim((string) ($post['title'] ?? '')) ?: 'Untitled post';
            $slug = 'posts/' . trim((string) ($post['slug'] ?? ''), '/');
            if (trim((string) ($post['excerpt'] ?? '')) === '') {
                $out[] = [
                    'group' => 'seo',
                    'title' => 'Post has no excerpt',
                    'slug' => $slug,
                    'detail' => '“' . $title . '” has no excerpt, so the blog index, feed and search results fall back to the start of the text.',
                ];
            }
        }
        if ($posts !== [] && !$feedWritten) {
            $out[] = [
                'group' => 'seo',
                'title' => 'Posts have no feed',
                'slug' => 'posts',
                'detail' => 'feed.xml has not been written yet. Publish all so readers can subscribe to the posts.',
            ];
        }
        return $out;
    }

    /**
     * Append Tissue's findings to a preflight.findings value.
     *
     * @param list<array<string, string>> $findings
     */
    public static function appendFindings(mixed $value, array $findings): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        foreach ($findings as $f) {
            if (in_array($f['group'] ?? '', self::FINDING_GROUPS, true)) {
                $value[] = $f;
            }
        }
        return $value;
    }

    /**
     * What Tissue adds to a page that visitors or the consent banner should know about.
     *
     * @param array<string, mixed> $design saved design options
     * @param array<string, mixed>|null $post the post this page shows, if it is a post page
     * @return list<array<string, mixed>>
     */
    public static function disclosures(array $design, ?array $post, string $plausibleHost = 'plausible.io'): array
    {
        $out = [];
        if (!empty($design['plausible'])) {
            $out[] = [
                'label' => 'Plausible Analytics',
                'provider' => $plausibleHost,
                'category' => 'statistics',
                'consent' => false,
                'personal_data' => false,
            ];
        }
        if ($post !== null) {
            if (!empty($design['post_comments'])) {
                $out[] = [
                    'label' => 'Comments',
                    'category' => 'form',
                    'consent' => false,
                    'personal_data' => true,
                ];
            }
            if (trim((string) ($post['author_name'] ?? '')) !== '') {
                $out[] = [
                    'label' => 'Author name' . (trim((string) ($post['author_url'] ?? '')) !== '' ? ' and link' : ''),
                    'category' => 'other',
                    'consent' => false,
                    'personal_data' => true,
                ];
            }
        }
        return $out;
    }

    /**
     * @param mixed $value
     * @param list<array<string, mixed>> $entries
     */
    public static function appendDisclosures(mixed $value, array $entries): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        foreach ($entries as $e) {
            if (trim((string) ($e['label'] ?? '')) !== '' && in_array($e['category'] ?? '', self::DISCLOSURE_CATEGORIES, true)) {
                $value[] = $e;
            }
        }
        return $value;
    }
}
