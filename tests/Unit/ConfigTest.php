<?php

declare(strict_types=1);

use Lapis\Forms\Turnstile;
use Lapis\LapisConfig;
use Lapis\Media\ImageSize;
use Lapis\Seo\OgImageStyle;

it('takes named image sizes as ImageSize objects', function () {
    $config = new LapisConfig(imageSizes: ['card' => new ImageSize(300, 200)]);

    expect(ImageSize::parse('card', null, $config->imageSizes)->width)
        ->toBe(300)
        ->and(ImageSize::parse('card', 'contain', $config->imageSizes)->fit)
        ->toBe('contain');
});

it('explains the old array form of image sizes', function () {
    new LapisConfig(imageSizes: ['card' => ['width' => 300, 'height' => 200]]);
})->throws(Lapis\SiteCodeWasInvalid::class, 'new ImageSize(');

it('checks the colors of the sharing image', function () {
    new OgImageStyle(background: 'red');
})->throws(Lapis\SiteCodeWasInvalid::class);

it('turns Turnstile on only with both keys', function () {
    expect(new Turnstile('site', 'secret')->enabled())
        ->toBeTrue()
        ->and(new Turnstile('site', null)->enabled())
        ->toBeFalse()
        ->and(new LapisConfig()->captcha)
        ->toBeNull()
        ->and(new LapisConfig()->notifyNewSignInIp)
        ->toBeTrue()
        ->and(new LapisConfig(notifyNewSignInIp: false)->notifyNewSignInIp)
        ->toBeFalse();
});

it('scales a size for 2x screens up to 6000 px, in the same proportions', function () {
    expect(new ImageSize(800, 600)->scaled(2))
        ->toMatchObject(['width' => 1600, 'height' => 1200])
        ->and(new ImageSize(4000, 2000)->scaled(2))
        ->toMatchObject(['width' => 6000, 'height' => 3000])
        ->and(new ImageSize(null, 5000)->scaled(2))
        ->toMatchObject(['width' => null, 'height' => 6000]);
});

it('trusts no proxy by default', function () {
    expect(new LapisConfig()->trustedProxies())->toBeEmpty();
});

it('reads the trusted proxies from TRUSTED_PROXIES, or from the config', function () {
    putenv('TRUSTED_PROXIES= 10.0.0.1, 192.168.0.0/16 ,,2001:db8::/32,*');

    try {
        expect(new LapisConfig()->trustedProxies())
            ->toBe(['10.0.0.1', '192.168.0.0/16', '2001:db8::/32', '*'])
            ->and(new LapisConfig(trustedProxies: ['172.16.0.0/12'])->trustedProxies())
            ->toBe(['172.16.0.0/12'])
            ->and(new LapisConfig(trustedProxies: ['private'])->trustedProxies())
            ->toContain('10.0.0.0/8');
    } finally {
        putenv('TRUSTED_PROXIES');
    }
});

it('refuses a trusted proxy that is no IP or range', function (string $entry) {
    new LapisConfig(trustedProxies: [$entry]);
})->with(['name', '10.0.0.0/33', '10.0.0.0/x', '300.1.1.1', '::1/129'])->throws(Lapis\SiteCodeWasInvalid::class, 'TRUSTED_PROXIES');

it('allows an editor client by address or CIDR', function () {
    $list = ['127.0.0.1', '10.0.0.0/8', '2001:db8::/32'];
    $ip = Tempest\Support\Ip\IpAddress::from(...);

    expect(Lapis\Http\IpAllowList::allows($list, $ip('10.2.3.4')))
        ->toBeTrue()
        ->and(Lapis\Http\IpAllowList::allows($list, $ip('2001:db8::7')))
        ->toBeTrue()
        ->and(Lapis\Http\IpAllowList::allows($list, $ip('8.8.8.8')))
        ->toBeFalse()
        ->and(Lapis\Http\IpAllowList::allows($list, null))
        ->toBeFalse()
        ->and(Lapis\Http\IpAllowList::allows([], null))
        ->toBeTrue();
});
