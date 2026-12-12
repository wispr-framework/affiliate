<?php

declare(strict_types=1);

/**
 * The affiliate rewriter: what it touches, what it leaves alone, and what it
 * must never do twice.
 *
 * Run: php8.6 packages/affiliate/tests/affiliate.php
 */

use Wispr\Affiliate\AffiliateError;
use Wispr\Affiliate\Merchants;

require __DIR__ . '/Harness.php';
require __DIR__ . '/bootstrap.php';

$h = new Harness();

$merchants = Merchants::fromArray([
    'merchants' => [
        'amazon.fr' => [
            'kind' => 'param',
            'param' => 'tag',
            'value' => 'happytodev067-21',
            'canonical' => 'https://www.amazon.fr/dp/{asin}/',
        ],
        'fnac.com' => [
            'kind' => 'wrap',
            'template' => 'https://www.awin1.com/cread.php?awinmid=12665&awinaffid={affiliate_id}&ued={url}',
            'affiliateId' => '99001',
        ],
    ],
]);

echo "param merchants\n";

$plain = 'https://www.amazon.fr/dp/B08N5WRWNW';
$tagged = $merchants->link($plain);
$h->ok('an Amazon URL gets the tag', str_contains($tagged, 'tag=happytodev067-21'));
$h->ok('the ASIN is kept', str_contains($tagged, 'B08N5WRWNW'));
$h->ok('the host survives with www', str_starts_with($tagged, 'https://www.amazon.fr/'));
$h->ok('calling it twice changes nothing', $merchants->link($tagged) === $tagged);

$noisy = 'https://www.amazon.fr/dp/B08N5WRWNW/ref=sr_1_1?keywords=pan&th=1';
$clean = $merchants->link($noisy);
$h->ok('a canonical form drops the noise', str_contains($clean, '/dp/B08N5WRWNW/') && !str_contains($clean, 'keywords'));
$h->ok('and still carries the tag', str_contains($clean, 'tag=happytodev067-21'));

$foreign = 'https://www.amazon.com/dp/B08N5WRWNW';
$h->ok('another Amazon marketplace is left alone', $merchants->link($foreign) === $foreign);

$wrongTag = 'https://www.amazon.fr/dp/B08N5WRWNW?tag=someone-else-21';
$h->ok('a foreign tag is replaced, not duplicated', substr_count($merchants->link($wrongTag), 'tag=') === 1);

$h->ok('a link without ASIN still gets the tag', str_contains($merchants->link('https://www.amazon.fr/gp/product/B000000000'), 'tag='));

echo "\nwrap merchants\n";

$fnac = 'https://www.fnac.com/a1234567/Livre';
$wrapped = $merchants->link($fnac);
$h->ok('the shop URL is wrapped', str_starts_with($wrapped, 'https://www.awin1.com/cread.php?'));
$h->ok('the target is encoded, not raw', str_contains($wrapped, rawurlencode($fnac)));
$h->ok('the affiliate id is filled', str_contains($wrapped, 'awinaffid=99001'));
$h->ok('an already wrapped link is not wrapped twice', $merchants->link($wrapped) === $wrapped);

echo "\nwhat it leaves alone\n";

$unknown = 'https://www.decathlon.fr/p/velo/_/R-p-123';
$h->ok('an unconfigured shop is untouched', $merchants->link($unknown) === $unknown);
$h->ok('a javascript: URL is untouched', $merchants->link('javascript:alert(1)') === 'javascript:alert(1)');
$h->ok('a relative URL is untouched', $merchants->link('/gifts/alice') === '/gifts/alice');
$h->ok('a lookalike domain is not matched', $merchants->link('https://notamazon.fr/dp/B08N5WRWNW') === 'https://notamazon.fr/dp/B08N5WRWNW');
$h->ok('a subdomain is matched', $merchants->merchantFor('https://smile.amazon.fr/dp/B08N5WRWNW') === 'amazon.fr');

$disabled = Merchants::fromArray(['enabled' => false, 'merchants' => ['amazon.fr' => ['kind' => 'param', 'param' => 'tag', 'value' => 'x']]]);
$h->ok('a disabled config rewrites nothing', $disabled->link($plain) === $plain);

echo "\nconfiguration\n";

$h->throws('an unknown key is refused', fn () => Merchants::fromArray(['merchant' => []]), AffiliateError::class, 'E_AFFILIATE_CONFIG');
$h->throws('an unknown kind is refused', fn () => Merchants::fromArray(['merchants' => ['a.fr' => ['kind' => 'magic']]]), AffiliateError::class, 'E_AFFILIATE_CONFIG');
$h->throws('a param merchant without a value is refused', fn () => Merchants::fromArray(['merchants' => ['a.fr' => ['kind' => 'param', 'param' => 'tag']]]), AffiliateError::class, 'E_AFFILIATE_CONFIG');
$h->throws('a wrap merchant without a template is refused', fn () => Merchants::fromArray(['merchants' => ['a.fr' => ['kind' => 'wrap']]]), AffiliateError::class, 'E_AFFILIATE_CONFIG');
$h->throws('an empty tag is refused rather than emitted', fn () => Merchants::fromArray(['merchants' => ['a.fr' => ['kind' => 'param', 'param' => 'tag', 'value' => '']]]), AffiliateError::class, 'E_AFFILIATE_CONFIG');

echo "\nASIN\n";

$h->ok('it reads /dp/', Merchants::asin('https://www.amazon.fr/dp/B08N5WRWNW/ref=x') === 'B08N5WRWNW');
$h->ok('it reads /gp/product/', Merchants::asin('https://www.amazon.fr/gp/product/B000000001') === 'B000000001');
$h->ok('it reads ?asin=', Merchants::asin('https://www.amazon.fr/x?asin=B000000002') === 'B000000002');
$h->ok('it refuses a short id', Merchants::asin('https://www.amazon.fr/dp/ABC') === null);

exit($h->report());
