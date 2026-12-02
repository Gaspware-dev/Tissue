<?php

declare(strict_types=1);

/** The outside-world settings, edited on the CMS Settings page in the studio. */
final class CmsSettings
{
    /**
     * Groups of settings. Type "secret" is stored encrypted and never sent back.
     * The three "host" keys are also declared in plugin.json: Sneeze only lets a plugin call
     * a host typed by an admin when the key is a declared text setting.
     *
     * @return list<array{title: string, help: string, fields: list<array{key: string, label: string, type: string, placeholder?: string}>}>
     */
    public static function groups(): array
    {
        return [
            [
                'title' => 'Mastodon',
                'help' => 'Announce a post when you press Announce on it.',
                'fields' => [
                    ['key' => 'mastodon_instance', 'label' => 'Server', 'type' => 'text', 'placeholder' => 'mastodon.social'],
                    ['key' => 'mastodon_token', 'label' => 'Access token (needs the write:statuses scope)', 'type' => 'secret'],
                ],
            ],
            [
                'title' => 'Bluesky',
                'help' => 'Announce a post when you press Announce on it.',
                'fields' => [
                    ['key' => 'bluesky_pds', 'label' => 'Server', 'type' => 'text', 'placeholder' => 'bsky.social'],
                    ['key' => 'bluesky_handle', 'label' => 'Handle', 'type' => 'text'],
                    ['key' => 'bluesky_password', 'label' => 'App password', 'type' => 'secret'],
                ],
            ],
            [
                'title' => 'Newsletter (Buttondown)',
                'help' => 'The sign-up form and email drafts.',
                'fields' => [
                    ['key' => 'buttondown_username', 'label' => 'Newsletter name (for the sign-up form)', 'type' => 'text'],
                    ['key' => 'buttondown_key', 'label' => 'API key (for email drafts)', 'type' => 'secret'],
                ],
            ],
            [
                'title' => 'Webmentions',
                'help' => 'Show mentions from other sites on your posts.',
                'fields' => [
                    ['key' => 'webmention_token', 'label' => 'webmention.io API token', 'type' => 'secret'],
                ],
            ],
            [
                'title' => 'Plausible',
                'help' => 'Visitor numbers in the studio, and the tracking script.',
                'fields' => [
                    ['key' => 'plausible_host', 'label' => 'Server (plausible.io unless self-hosted)', 'type' => 'text', 'placeholder' => 'plausible.io'],
                    ['key' => 'plausible_site', 'label' => 'Site name, if not this site\'s host name', 'type' => 'text'],
                    ['key' => 'plausible_key', 'label' => 'Stats API key', 'type' => 'secret'],
                ],
            ],
        ];
    }

    /** @return array<string, string> key => type */
    public static function types(): array
    {
        $out = [];
        foreach (self::groups() as $group) {
            foreach ($group['fields'] as $field) {
                $out[$field['key']] = $field['type'];
            }
        }
        return $out;
    }

    /** @return array{ok: true, groups: list<array<string, mixed>>} */
    public static function read(PluginApi $api): array
    {
        $groups = self::groups();
        foreach ($groups as &$group) {
            foreach ($group['fields'] as &$field) {
                if ($field['type'] === 'secret') {
                    $field['set'] = (string) $api->secret($field['key']) !== '';
                } else {
                    $field['value'] = (string) $api->option($field['key'], '');
                }
            }
            unset($field);
        }
        unset($group);
        return ['ok' => true, 'groups' => $groups];
    }

    /**
     * Save text values, and secrets that were typed. A secret left blank is kept; "clear" lists secrets to remove.
     *
     * @param array<string, mixed> $body
     * @return array{ok: true, groups: list<array<string, mixed>>}
     */
    public static function save(PluginApi $api, array $body): array
    {
        $values = is_array($body['values'] ?? null) ? $body['values'] : [];
        $clear = is_array($body['clear'] ?? null) ? array_map('strval', $body['clear']) : [];
        foreach (self::types() as $key => $type) {
            if ($type === 'secret') {
                if (in_array($key, $clear, true)) {
                    $api->setSecret($key, null);
                } elseif (isset($values[$key]) && is_string($values[$key]) && trim($values[$key]) !== '') {
                    $api->setSecret($key, trim($values[$key]));
                }
            } elseif (array_key_exists($key, $values)) {
                $value = trim((string) $values[$key]);
                $api->setOption($key, $value === '' ? null : mb_substr($value, 0, 300));
            }
        }
        return self::read($api);
    }
}
