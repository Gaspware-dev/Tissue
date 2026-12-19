<?php

declare(strict_types=1);

/**
 * Remote JSON mapping and block binding. Mapping and list filtering take arrays
 * so tests do not need PluginApi.
 */
class CmsSync
{
    /**
     * @param array<string, mixed> $config
     * @return array{ok: true, items: list<array{external_id: string, data: array<string, mixed>}>}|array{ok: false, error: string}
     */
    public static function mapPayload(mixed $payload, array $config): array
    {
        $list = self::pluck($payload, trim((string) ($config['list_path'] ?? '')));
        if (!is_array($list)) {
            return ['ok' => false, 'error' => 'CMS response is not a list'];
        }
        if ($list !== [] && !array_is_list($list)) {
            $list = [$list];
        }

        $idPath = trim((string) ($config['id_path'] ?? ''));
        if ($idPath === '') {
            $idPath = 'id';
        }
        $mapping = is_array($config['mapping'] ?? null) ? $config['mapping'] : [];
        $items = [];
        foreach ($list as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            $externalId = self::pluck($item, $idPath);
            if (!is_scalar($externalId) || (string) $externalId === '') {
                $externalId = (string) $index;
            }
            $mapped = $mapping === [] ? $item : [];
            foreach ($mapping as $field => $path) {
                $mapped[(string) $field] = self::pluck($item, (string) $path);
            }
            $items[] = [
                'external_id' => (string) $externalId,
                'data' => $mapped,
            ];
        }

        return ['ok' => true, 'items' => $items];
    }

    /** Largest remote response read, in bytes. */
    public const MAX_BYTES = 2097152;

    /**
     * Fetch a remote JSON file for a source. The address is chosen by an admin, so it must not reach the
     * server's own network: https only, every address the host resolves to must be public, the request is
     * pinned to the address that was checked, redirects are not followed, and the answer is capped.
     *
     * @return array{ok: true, payload: mixed}|array{ok: false, error: string}
     */
    public static function fetch(string $url): array
    {
        $error = self::urlError($url);
        if ($error !== null) {
            return ['ok' => false, 'error' => $error];
        }
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'error' => 'The PHP curl extension is needed to fetch a source'];
        }
        $parts = parse_url(trim($url));
        $host = strtolower((string) $parts['host']);
        $port = (int) ($parts['port'] ?? 443);
        $ip = self::publicAddress($host);
        if ($ip === null) {
            return ['ok' => false, 'error' => 'That address is not a public host'];
        }
        $body = '';
        $tooBig = false;
        $ch = curl_init(trim($url));
        curl_setopt_array($ch, [
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $ip],
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooBig): int {
                $body .= $chunk;
                if (strlen($body) > self::MAX_BYTES) {
                    $tooBig = true;
                    return 0;
                }
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($tooBig) {
            return ['ok' => false, 'error' => 'The response is larger than 2 MB'];
        }
        if ($ok === false || $status < 200 || $status >= 300) {
            return ['ok' => false, 'error' => $status >= 300 && $status < 400 ? 'The address redirects; use the final address' : 'Failed to fetch CMS URL'];
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'error' => 'CMS response was not JSON'];
        }
        return ['ok' => true, 'payload' => $decoded];
    }

    /** The first address of a host when every address it resolves to is public, else null. */
    public static function publicAddress(string $host): ?string
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $addresses = [$host];
        } else {
            $addresses = [];
            foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
                $addresses[] = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
            }
        }
        $addresses = array_values(array_filter($addresses, static fn (string $a): bool => $a !== ''));
        if ($addresses === []) {
            return null;
        }
        foreach ($addresses as $address) {
            if (!self::isPublicAddress($address)) {
                return null;
            }
        }
        return $addresses[0];
    }

    public static function isPublicAddress(string $address): bool
    {
        if (str_starts_with(strtolower($address), '::ffff:')) {
            $address = substr($address, 7);
        }
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && !preg_match('/^(0\.|169\.254\.|100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.)/', $address);
    }

    public static function urlError(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\r\n\0]/', $url)) {
            return 'A valid http(s) URL is required';
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return 'A valid http(s) URL is required';
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https' || empty($parts['host'])) {
            return 'A valid https URL is required';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'A valid http(s) URL is required';
        }
        return null;
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    public static function listItems(array $entries, int $limit, mixed $tag, mixed $category): array
    {
        if ($limit < 1) {
            $limit = 10;
        }
        if ($limit > 100) {
            $limit = 100;
        }
        $items = [];
        foreach ($entries as $entry) {
            $row = is_array($entry['data'] ?? null) ? $entry['data'] : [];
            $externalId = array_key_exists('external_id', $entry)
                ? (string) $entry['external_id']
                : (string) ($row['id'] ?? '');
            $row['id'] = $externalId;
            $slug = is_scalar($row['slug'] ?? null) ? trim((string) $row['slug']) : '';
            if ($slug === '') {
                $slug = $externalId;
            }
            $url = $row['url'] ?? '';
            $row['url'] = is_string($url) && $url !== '' ? $url : ('posts/' . $slug . '.html');
            if (!self::accepts($row['tags'] ?? [], $tag)) {
                continue;
            }
            if (!self::accepts($row['categories'] ?? [], $category)) {
                continue;
            }
            $items[] = $row;
            if (count($items) >= $limit) {
                break;
            }
        }
        return $items;
    }

    /**
     * Compile-time overlay. List blocks gain items. Entry blocks gain entry fields.
     *
     * @param list<array<string, mixed>> $blocks
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    public static function overlay(array $blocks, array $entries): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            $slug = (string) ($block['block_type']['slug'] ?? $block['slug'] ?? '');
            $cms = is_array($data['_cms'] ?? null) ? $data['_cms'] : null;
            if (CmsStore::isListSlug($slug)) {
                $sourceId = (int) ($cms['source_id'] ?? 0);
                $matched = self::entriesFor($entries, $sourceId);
                $data['items'] = $sourceId > 0
                    ? self::listItems(
                        $matched,
                        (int) ($data['limit'] ?? 10),
                        $data['tag'] ?? '',
                        $data['category'] ?? ''
                    )
                    : [];
                $block['data'] = $data;
            } elseif ($cms !== null) {
                $key = $cms['entry_key'] ?? null;
                if ($key !== null && $key !== '') {
                    $sourceId = (int) ($cms['source_id'] ?? 0);
                    $entry = self::findEntry($entries, $sourceId, (string) $key);
                    if ($entry !== null) {
                        $merged = array_merge($data, is_array($entry['data'] ?? null) ? $entry['data'] : []);
                        $merged['_cms'] = $cms;
                        $block['data'] = $merged;
                    }
                }
            }
            if (isset($block['children']) && is_array($block['children'])) {
                $block['children'] = self::overlay($block['children'], $entries);
            }
            $out[] = $block;
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    public static function entriesFor(array $entries, int $sourceId): array
    {
        $matched = [];
        foreach ($entries as $entry) {
            if ((int) ($entry['source_id'] ?? 0) === $sourceId) {
                $matched[] = $entry;
            }
        }
        return $matched;
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return array<string, mixed>|null
     */
    public static function findEntry(array $entries, int $sourceId, string $externalId): ?array
    {
        foreach ($entries as $entry) {
            if ((int) ($entry['source_id'] ?? 0) === $sourceId && (string) ($entry['external_id'] ?? '') === $externalId) {
                return $entry;
            }
        }
        return null;
    }

    public static function pluck(mixed $data, string $path): mixed
    {
        if ($path === '') {
            return $data;
        }
        $cur = $data;
        foreach (explode('.', $path) as $part) {
            if (!is_array($cur) || !array_key_exists($part, $cur)) {
                return null;
            }
            $cur = $cur[$part];
        }
        return $cur;
    }

    private static function accepts(mixed $value, mixed $filter): bool
    {
        $needles = [];
        foreach (is_array($filter) ? $filter : [$filter] as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $item = trim((string) $item);
            if ($item !== '') {
                $needles[] = $item;
            }
        }
        if ($needles === []) {
            return true;
        }
        $haystack = [];
        if (is_string($value)) {
            foreach (preg_split('/\s*,\s*/', $value) ?: [] as $item) {
                if ($item !== '') {
                    $haystack[] = $item;
                }
            }
        } elseif (is_array($value)) {
            foreach ($value as $item) {
                if (!is_scalar($item)) {
                    continue;
                }
                $item = trim((string) $item);
                if ($item !== '') {
                    $haystack[] = $item;
                }
            }
        }
        foreach ($needles as $needle) {
            if (in_array($needle, $haystack, true)) {
                return true;
            }
        }
        return false;
    }
}
