<?php

declare(strict_types=1);

/**
 * Block types the CMS ships in code (Plugin API 7, registerBlockType()). Sneeze stores a type as
 * "cms-<slug>" and fills it from a render callback; the CMS keeps its Mustache templates and runs
 * them through Sneeze's own interpolator, so the HTML stays what it was.
 */
final class CmsBlockTypes
{
    public const PREFIX = 'cms-';

    /** Slug Sneeze stores a definition under: "cms-" plus the spec slug. */
    public static function storedSlug(string $defSlug): string
    {
        return self::PREFIX . self::specSlug($defSlug);
    }

    /** The registerBlockType() slug: the definition's slug without a leading "cms-", hyphenated. */
    public static function specSlug(string $defSlug): string
    {
        $slug = CmsStore::blockSlug($defSlug);
        return str_starts_with($slug, self::PREFIX) ? substr($slug, strlen(self::PREFIX)) : $slug;
    }

    /**
     * The registerBlockType() spec for a definition.
     *
     * @param array<string, mixed> $def name, slug, category, icon, schema, html, css, js
     * @param callable(array<string, mixed>, array<string, mixed>): array<string, mixed>|null $fill adds the block's data
     * @return array<string, mixed>
     */
    public static function spec(array $def, ?callable $fill = null): array
    {
        return [
            'slug' => self::specSlug((string) $def['slug']),
            'name' => (string) $def['name'],
            'category' => (string) ($def['category'] ?? 'cms'),
            'icon' => (string) ($def['icon'] ?? '■'),
            'schema' => is_array($def['schema'] ?? null) ? $def['schema'] : [],
            'css' => (string) ($def['css'] ?? ''),
            'js' => (string) ($def['js'] ?? ''),
            'render' => static function (array $data, array $context) use ($def, $fill): string {
                if ($fill !== null) {
                    $data = $fill($data, $context);
                }
                $preview = !empty($context['preview']);
                $html = self::render($def, $data, $preview);
                if ($preview && trim($html) === '') {
                    // Blocks that depend on the page around them print nothing on their own; say why in the editor.
                    return self::hint((string) ($def['hint'] ?? '') ?: 'Nothing to show here yet.');
                }
                return $html;
            },
        ];
    }

    /** Editor-only note for a block that publishes as nothing. Never part of a published page. */
    public static function hint(string $text): string
    {
        return '<div style="padding:.75rem 1rem;margin:.5rem 0;border:1px dashed #999;border-radius:6px;color:#666;font:14px/1.4 system-ui,sans-serif">'
            . htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</div>';
    }

    /**
     * Run a definition's template the way Sneeze runs a stored block type: text areas (and, in the
     * studio preview, text fields) and coloured fields print raw, because Sneeze has already made
     * them safe or wrapped them for inline editing.
     *
     * @param array<string, mixed> $def
     * @param array<string, mixed> $data
     */
    public static function render(array $def, array $data, bool $preview): string
    {
        $colored = class_exists('BlockOptions') ? array_keys(BlockOptions::fieldColors($data)) : [];
        $template = self::promote((string) ($def['html'] ?? ''), is_array($def['schema'] ?? null) ? $def['schema'] : [], $preview, $colored);
        return (new Interpolator())->render($template, $data);
    }

    /**
     * {{field}} becomes {{{field}}} for the fields Sneeze prints raw.
     *
     * @param array<string, mixed> $schema
     * @param list<string> $colored
     */
    public static function promote(string $html, array $schema, bool $preview, array $colored = []): string
    {
        foreach ((array) ($schema['fields'] ?? []) as $field) {
            if (!is_array($field)) {
                continue;
            }
            $name = (string) ($field['name'] ?? '');
            $kind = (string) ($field['type'] ?? 'text');
            if ($name === '' || ($kind !== 'textarea' && !($preview && $kind === 'text') && !in_array($name, $colored, true))) {
                continue;
            }
            $html = preg_replace('/(?<!\{)\{\{\s*' . preg_quote($name, '/') . '\s*\}\}(?!\})/', '{{{' . $name . '}}}', $html) ?? $html;
        }
        return $html;
    }

    /**
     * Turn the block types the CMS saved before API 7 into managed ones in place, so every page
     * keeps its blocks: the row keeps its id, takes the stored slug, and is flagged managed.
     * Returns how many rows changed.
     *
     * @param list<array<string, mixed>> $defs
     */
    public static function adopt(array $defs): int
    {
        if (!class_exists('Database')) {
            return 0;
        }
        $pdo = Database::pdo();
        $changed = 0;
        foreach ($defs as $def) {
            $old = CmsStore::blockSlug((string) $def['slug']);
            $new = self::storedSlug((string) $def['slug']);
            $rows = $pdo->prepare('SELECT id, slug, is_system FROM block_types WHERE slug IN (?, ?)');
            $rows->execute([$old, $new]);
            $found = [];
            foreach ($rows->fetchAll() as $row) {
                $found[(string) $row['slug']] = $row;
            }
            $row = $found[$old] ?? null;
            if ($row === null || (int) $row['is_system'] === 2) {
                continue;
            }
            if ($old !== $new && isset($found[$new])) {
                continue; // Both exist: leave the old one alone rather than merge by guess.
            }
            $pdo->prepare('UPDATE block_types SET slug = ?, is_system = 2 WHERE id = ?')->execute([$new, (int) $row['id']]);
            $changed++;
        }
        return $changed;
    }
}
