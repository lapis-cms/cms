<?php

declare(strict_types=1);

namespace Lapis\View;

use Lapis\LapisConfig;
use Lapis\Locale\LocaleContext;
use Lapis\Support\Files;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Tempest\Container\Singleton;
use Tempest\Intl\IntlConfig;
use Tempest\Support\Json\Exception\JsonCouldNotBeDecoded;

use function array_filter;
use function array_merge;
use function hash;
use function implode;
use function is_array;
use function is_string;
use function str_contains;
use function str_ends_with;
use function Tempest\Support\Arr\dot;
use function Tempest\Support\Filesystem\read_file;
use function Tempest\Support\Json\decode;

/**
 * @internal The messages the editor's t() formats: Lapis's and the plugins'
 * (the site's overriding them), English under the site's language. Not
 * Tempest's own (validation, router): the server formats those.
 */
#[Singleton]
final class EditorStrings
{
    /** @var array<string, array<string, string>> cached message maps keyed by locale pair + file signatures */
    private array $cache = [];

    /** The translator's configuration (the message files), and the editor's language: not the content's. */
    public function __construct(
        private readonly IntlConfig $intl,
        private readonly LapisConfig $config,
    ) {}

    /**
     * @return array<string, string> key => MessageFormat 2 message
     *
     * @throws ParseException|JsonCouldNotBeDecoded a file that is not YAML or JSON (Tempest's translator fails on it too)
     */
    public function all(): array
    {
        $editor = $this->config->isMultilingual() || null !== $this->config->editorLocale
            ? LocaleContext::toTempestLocale($this->config->effectiveEditorLocale())
            : $this->intl->currentLocale;
        $signatures = [$this->intl->fallbackLocale->value, $editor->value];
        $files = [];

        foreach ([$this->intl->fallbackLocale, $editor] as $locale) {
            foreach ($this->intl->translationMessagePaths[$locale->value] ?? [] as $file) {
                if (str_contains($file, '/tempest/framework/')) {
                    continue;
                }

                $files[] = $file;
                $signatures[] = $file . ':' . Files::modified($file);
            }
        }

        $cacheKey = hash('xxh128', implode("\0", $signatures));
        $cached = $this->cache[$cacheKey] ?? null;

        if (null !== $cached) {
            return $cached;
        }

        $layers = [];

        foreach ($files as $file) {
            $layers[] = self::messages($file);
        }

        return $this->cache[$cacheKey] = array_filter(array_merge(...$layers), is_string(...));
    }

    /**
     * @return array<string, mixed> the file's messages, by dotted key
     *
     * @throws ParseException|JsonCouldNotBeDecoded
     */
    private static function messages(string $file): array
    {
        $contents = read_file($file);

        return self::dotted(str_ends_with($file, '.json') ? decode($contents) : Yaml::parse($contents));
    }

    /** @return array<string, mixed> */
    private static function dotted(mixed $messages): array
    {
        return is_array($messages) ? dot($messages) : [];
    }
}
