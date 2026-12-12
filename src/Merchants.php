<?php

declare(strict_types=1);

namespace Wispr\Affiliate;

/**
 * Turns a shop URL into a tracked one, at render time.
 *
 * Two shapes cover every network in practice:
 *
 *   - `param` — Amazon and friends: keep the URL, add or replace a query
 *     parameter (`?tag=…`);
 *   - `wrap` — Awin, Rakuten, Effiliation: put the whole URL inside a redirect
 *     (`https://www.awin1.com/cread.php?…&ued=<encoded url>`).
 *
 * Rewriting at render and not at save time is the whole point: the stored URL
 * stays canonical, so a new tag applies to every row, including old ones.
 */
final class Merchants
{
    /**
     * `kind` is `param` or `wrap`; a param merchant carries `param` and `value`,
     * a wrap merchant carries `template`. `canonical` and `affiliateId` are
     * optional. The shapes are validated in fromArray(), so the constructor
     * takes a plain array and the checks live in one place.
     *
     * @param array<string, array<string, mixed>> $merchants
     */
    private function __construct(
        private readonly array $merchants,
        private readonly bool $enabled,
    ) {
    }

    /** @param array<string, mixed> $config the array from config/affiliate.php */
    public static function fromArray(array $config): self
    {
        $known = ['enabled', 'merchants'];
        $unknown = array_diff(array_keys($config), $known);

        if ($unknown !== []) {
            throw new AffiliateError(
                'E_AFFILIATE_CONFIG',
                'Unknown key in the affiliate configuration: ' . implode(', ', $unknown) . '.',
                'Known keys: enabled, merchants.',
            );
        }

        $merchants = [];

        foreach ($config['merchants'] ?? [] as $domain => $spec) {
            if (!is_array($spec)) {
                throw new AffiliateError('E_AFFILIATE_CONFIG', "The entry for {$domain} must be an array.");
            }

            $kind = $spec['kind'] ?? null;

            if (!in_array($kind, ['param', 'wrap'], true)) {
                throw new AffiliateError(
                    'E_AFFILIATE_CONFIG',
                    "The entry for {$domain} needs a kind: param or wrap.",
                );
            }

            if ($kind === 'param' && (!isset($spec['param']) || !isset($spec['value']) || (string) $spec['value'] === '')) {
                throw new AffiliateError(
                    'E_AFFILIATE_CONFIG',
                    "A param merchant needs a param name and a non-empty value ({$domain}).",
                );
            }

            if ($kind === 'wrap' && !isset($spec['template'])) {
                throw new AffiliateError(
                    'E_AFFILIATE_CONFIG',
                    "A wrap merchant needs a template with {url} ({$domain}).",
                );
            }

            $merchants[strtolower((string) $domain)] = $spec;
        }

        return new self($merchants, (bool) ($config['enabled'] ?? true));
    }

    /** The configured merchant covering this URL, if any. */
    public function merchantFor(string $url): ?string
    {
        $host = self::host($url);

        if ($host === null) {
            return null;
        }

        foreach ($this->merchants as $domain => $_) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return $domain;
            }
        }

        return null;
    }

    /**
     * The tracked link, or the URL unchanged when no merchant matches.
     *
     * Calling it twice gives the same result: a link that already carries the tag
     * is not wrapped again, and not double-tagged.
     */
    public function link(string $url): string
    {
        if (!$this->enabled) {
            return $url;
        }

        $domain = $this->merchantFor($url);

        if ($domain === null) {
            return $url;
        }

        $spec = $this->merchants[$domain];

        if ($spec['kind'] === 'param') {
            return $this->param($url, $spec);
        }

        return $this->wrap($url, $spec);
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function param(string $url, array $spec): string
    {
        $param = (string) $spec['param'];
        $value = (string) $spec['value'];

        if (str_contains($url, $param . '=' . $value)) {
            return $url;
        }

        $base = $url;

        // A canonical form normalises the noisy part of a shop URL (/ref=…,
        // tracking, locale) and keeps the identifier that matters.
        if (isset($spec['canonical'])) {
            $asin = self::asin($url);

            if ($asin !== null) {
                $base = str_replace('{asin}', $asin, (string) $spec['canonical']);
            }
        }

        $parts = parse_url($base);

        if ($parts === false || !isset($parts['host'])) {
            return $url;
        }

        parse_str($parts['query'] ?? '', $query);
        $query[$param] = $value;

        $rebuilt = ($parts['scheme'] ?? 'https') . '://' . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . ($parts['path'] ?? '/')
            . '?' . http_build_query($query)
            . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');

        return $rebuilt;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function wrap(string $url, array $spec): string
    {
        $template = (string) $spec['template'];

        // Already wrapped by this network: the second call would double-redirect.
        $wrapperHost = self::host($template);

        if ($wrapperHost !== null && self::host($url) === $wrapperHost) {
            return $url;
        }

        return str_replace(
            ['{url}', '{affiliate_id}'],
            [rawurlencode($url), (string) ($spec['affiliateId'] ?? '')],
            $template,
        );
    }

    /** The ASIN of an Amazon product URL, or null. */
    public static function asin(string $url): ?string
    {
        foreach (['~\/dp\/([A-Z0-9]{10})~i', '~\/gp\/product\/([A-Z0-9]{10})~i', '~[?&]asin=([A-Z0-9]{10})~i'] as $pattern) {
            if (preg_match($pattern, $url, $matches) === 1) {
                return strtoupper($matches[1]);
            }
        }

        return null;
    }

    private static function host(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (!is_string($host) || $host === '') {
            return null;
        }

        $host = strtolower($host);

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
