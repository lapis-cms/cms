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
        ->toBeNull();
});

it('scales a size for 2x screens up to 6000 px, in the same proportions', function () {
    expect(new ImageSize(800, 600)->scaled(2))
        ->toMatchObject(['width' => 1600, 'height' => 1200])
        ->and(new ImageSize(4000, 2000)->scaled(2))
        ->toMatchObject(['width' => 6000, 'height' => 3000])
        ->and(new ImageSize(null, 5000)->scaled(2))
        ->toMatchObject(['width' => null, 'height' => 6000]);
});
