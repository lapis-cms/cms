<?php

declare(strict_types=1);

namespace Lapis\Seo;

/**
 * Structured data (JSON-LD) for the home page, filled from the settings.
 *
 *   schema: new SchemaOrg(type: 'LocalBusiness', extra: ['priceRange' => '$$'])
 *   schema: new SchemaOrg(type: 'Bakery', properties: ['name' => 'site_name', 'telephone' => 'phone'])
 *
 * properties: schema.org property => settings key. Without it: name←site_name,
 * telephone←phone, email←email, address←address, logo←logo, image←og_image.
 */
final readonly class SchemaOrg
{
    /** Which global setting fills which schema.org property by default. */
    public const array DEFAULT_PROPERTIES = ['name' => 'site_name', 'telephone' => 'phone', 'email' => 'email', 'address' => 'address', 'logo' => 'logo', 'image' => 'og_image'];

    /**
     * @param array<string, string>|null $properties schema.org property => settings key
     * @param array<string, mixed> $extra fixed values, e.g. ['priceRange' => '$$']
     */
    public function __construct(
        public string $type = 'Organization',
        public ?array $properties = null,
        public array $extra = [],
    ) {}
}
