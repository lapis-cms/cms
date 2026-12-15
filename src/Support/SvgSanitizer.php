<?php

declare(strict_types=1);

namespace Lapis\Support;

use DOMAttr;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMNodeList;
use DOMXPath;
use RuntimeException;

use function in_array;
use function iterator_to_array;
use function libxml_clear_errors;
use function libxml_use_internal_errors;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function str_starts_with;
use function strtolower;
use function Tempest\Intl\translate;
use function trim;

use const LIBXML_NOBLANKS;
use const LIBXML_NONET;
use const XML_CDATA_SECTION_NODE;
use const XML_TEXT_NODE;

/**
 * Makes an uploaded SVG safe to serve from the site's own origin, without
 * relying on a Content-Security-Policy header (in production the web server
 * serves uploads itself). SVGs are documents and can run script when opened
 * directly, so this is an allow-list: only known drawing elements and
 * attributes stay, everything else goes.
 *
 * - elements: SVG drawing, text, gradients, patterns, masks, filters; no
 *   script, foreignObject, animation, links, or anything in another namespace
 *   (XHTML, Inkscape metadata …); an unknown element goes with its content;
 * - attributes: geometry and presentation; xlink:href, xml:space, xml:lang;
 *   no event handlers, no other namespaces;
 * - references: href only to "#id" (an <image> also to an embedded raster
 *   data: URL); url(…) only to "#id"; CSS without @import, expression() and
 *   the like;
 * - no DOCTYPE or ENTITY (XXE), no comments or processing instructions.
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect an allow-list sanitizer: each check is one rule of what SVG may contain.
final class SvgSanitizer
{
    /** The SVG namespace. */
    private const string SVG = 'http://www.w3.org/2000/svg';
    /** The XLink namespace (xlink:href). */
    private const string XLINK = 'http://www.w3.org/1999/xlink';
    /** The XML namespace (xml:space). */
    private const string XML = 'http://www.w3.org/XML/1998/namespace';

    /** Lowercase local names. */
    private const array ELEMENTS = [
        'svg',
        'g',
        'defs',
        'symbol',
        'use',
        'title',
        'desc',
        'switch',
        'path',
        'rect',
        'circle',
        'ellipse',
        'line',
        'polyline',
        'polygon',
        'text',
        'tspan',
        'textpath',
        'lineargradient',
        'radialgradient',
        'stop',
        'pattern',
        'clippath',
        'mask',
        'marker',
        'image',
        'style',
        'filter',
        'feblend',
        'fecolormatrix',
        'fecomponenttransfer',
        'fecomposite',
        'feconvolvematrix',
        'fediffuselighting',
        'fedisplacementmap',
        'fedistantlight',
        'fedropshadow',
        'feflood',
        'fefunca',
        'fefuncb',
        'fefuncg',
        'fefuncr',
        'fegaussianblur',
        'femerge',
        'femergenode',
        'femorphology',
        'feoffset',
        'fepointlight',
        'fespecularlighting',
        'fespotlight',
        'fetile',
        'feturbulence',
    ];

    /** Lowercase names of attributes without a namespace. */
    private const array ATTRIBUTES = [
        'id',
        'class',
        'style',
        'transform',
        'viewbox',
        'preserveaspectratio',
        'version',
        'baseprofile',
        'width',
        'height',
        'x',
        'y',
        'x1',
        'y1',
        'x2',
        'y2',
        'cx',
        'cy',
        'r',
        'rx',
        'ry',
        'fx',
        'fy',
        'fr',
        'd',
        'points',
        'pathlength',
        'href',
        'fill',
        'fill-opacity',
        'fill-rule',
        'stroke',
        'stroke-width',
        'stroke-linecap',
        'stroke-linejoin',
        'stroke-miterlimit',
        'stroke-dasharray',
        'stroke-dashoffset',
        'stroke-opacity',
        'opacity',
        'color',
        'display',
        'visibility',
        'overflow',
        'clip-path',
        'clip-rule',
        'clippathunits',
        'mask',
        'maskunits',
        'maskcontentunits',
        'marker-start',
        'marker-mid',
        'marker-end',
        'markerwidth',
        'markerheight',
        'markerunits',
        'refx',
        'refy',
        'orient',
        'filter',
        'filterunits',
        'primitiveunits',
        'gradientunits',
        'gradienttransform',
        'spreadmethod',
        'offset',
        'stop-color',
        'stop-opacity',
        'patternunits',
        'patterncontentunits',
        'patterntransform',
        'font-family',
        'font-size',
        'font-weight',
        'font-style',
        'font-variant',
        'font-stretch',
        'text-anchor',
        'dominant-baseline',
        'alignment-baseline',
        'baseline-shift',
        'letter-spacing',
        'word-spacing',
        'text-decoration',
        'writing-mode',
        'direction',
        'unicode-bidi',
        'dx',
        'dy',
        'rotate',
        'textlength',
        'lengthadjust',
        'startoffset',
        'method',
        'spacing',
        'side',
        'mix-blend-mode',
        'isolation',
        'paint-order',
        'vector-effect',
        'shape-rendering',
        'text-rendering',
        'image-rendering',
        'color-interpolation',
        'color-interpolation-filters',
        'color-rendering',
        'flood-color',
        'flood-opacity',
        'lighting-color',
        'in',
        'in2',
        'result',
        'stddeviation',
        'mode',
        'operator',
        'k1',
        'k2',
        'k3',
        'k4',
        'values',
        'type',
        'tablevalues',
        'slope',
        'intercept',
        'amplitude',
        'exponent',
        'scale',
        'xchannelselector',
        'ychannelselector',
        'basefrequency',
        'numoctaves',
        'seed',
        'stitchtiles',
        'radius',
        'order',
        'kernelmatrix',
        'divisor',
        'bias',
        'targetx',
        'targety',
        'edgemode',
        'preservealpha',
        'surfacescale',
        'diffuseconstant',
        'specularconstant',
        'specularexponent',
        'kernelunitlength',
        'azimuth',
        'elevation',
        'pointsatx',
        'pointsaty',
        'pointsatz',
        'limitingconeangle',
        'z',
        'requiredfeatures',
        'requiredextensions',
        'systemlanguage',
        'lang',
        'role',
        'aria-label',
        'aria-labelledby',
        'aria-describedby',
        'aria-hidden',
        'focusable',
    ];

    /** @throws RuntimeException not an SVG, or one with a DOCTYPE */
    public static function clean(string $svg): string
    {
        $matched = 1 === preg_match('/<!(DOCTYPE|ENTITY)/i', $svg);

        if ($matched) {
            throw new RuntimeException(translate('lapis.support.svg_may_not_contain_doctype'));
        }

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($svg, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $document->documentElement;

        if (! $loaded || null === $root || strtolower((string) $root->localName) !== 'svg' || ! self::isSvgNamespace($root)) {
            throw new RuntimeException(translate('lapis.support.not_valid_svg_file'));
        }

        // Comments and processing instructions (e.g. xml-stylesheet), anywhere.
        // A copy of each node list: removing from a live list while walking it skips nodes.
        // mixed: Mago 1.62 and 1.66 disagree on whether query() can return false.
        /** @var mixed $found */
        $found = new DOMXPath($document)->query('//comment() | //processing-instruction()');
        $nodes = $found instanceof DOMNodeList ? iterator_to_array($found) : [];

        foreach ($nodes as $node) {
            if (! $node instanceof DOMNode) {
                continue;
            }

            $node->parentNode?->removeChild($node);
        }

        self::cleanElement($root);

        // Browsers render an .svg file as SVG only in the SVG namespace.
        if (null === $root->namespaceURI) {
            $root->setAttribute('xmlns', self::SVG);
        }

        return (string) $document->saveXML($root);
    }

    /** Removes an element's unsafe attributes. */
    private static function cleanElement(DOMElement $element): void
    {
        $attributes = null === $element->attributes ? [] : iterator_to_array($element->attributes);

        foreach ($attributes as $attribute) {
            $allowedAttribute = self::allowedAttribute($element, $attribute);

            if ($allowedAttribute) {
                continue;
            }

            $element->removeAttributeNode($attribute);
        }

        $children = iterator_to_array($element->childNodes);

        foreach ($children as $child) {
            $kept = $child instanceof DOMElement
                ? self::allowedElement($child)
                : in_array($child->nodeType, [XML_TEXT_NODE, XML_CDATA_SECTION_NODE], strict: true);

            if (! $kept) {
                $element->removeChild($child);

                continue;
            }

            if ($child instanceof DOMElement) {
                self::cleanElement($child);
            }
        }

        // A <style> keeps only its text, and only safe CSS.
        if (strtolower((string) $element->localName) === 'style') {
            $styleChildren = iterator_to_array($element->childNodes);

            foreach ($styleChildren as $child) {
                if (! $child instanceof DOMElement) {
                    continue;
                }

                $element->removeChild($child);
            }

            if (! self::safeCss($element->textContent)) {
                $element->parentNode?->removeChild($element);
            }
        }
    }

    /**
     * Whether an element is an SVG element on the allow-list.
     *
     * @pure
     */
    private static function allowedElement(DOMElement $element): bool
    {
        return self::isSvgNamespace($element) && in_array(strtolower((string) $element->localName), self::ELEMENTS, strict: true);
    }

    /** Whether an attribute is known and its value safe (no script, no outside reference). */
    private static function allowedAttribute(DOMElement $element, DOMAttr $attribute): bool
    {
        $name = strtolower((string) $attribute->localName);
        $value = $attribute->value;

        $known = match ($attribute->namespaceURI) {
            null => in_array($name, self::ATTRIBUTES, strict: true),
            self::XLINK => 'href' === $name,
            self::XML => in_array($name, ['space', 'lang'], strict: true),
            default => false,
        };

        if (! $known) {
            return false;
        }

        if ('href' === $name) {
            return self::safeReference($value, image: strtolower((string) $element->localName) === 'image');
        }

        if ('style' === $name) {
            return self::safeCss($value);
        }

        return self::safeValue($value);
    }

    /** "#id"; an <image> may also embed a raster image (never another SVG). */
    private static function safeReference(string $value, bool $image): bool
    {
        $value = trim(preg_replace('/[\x00-\x20]+/', replacement: '', subject: $value) ?? '');

        $id = 1 === preg_match('/^#[A-Za-z_][\w.:-]*$/', $value);
        $raster = 1 === preg_match('#^data:image/(png|jpe?g|gif|webp);base64,[A-Za-z0-9+/=]+$#i', $value);

        return $id || $image && $raster;
    }

    /**
     * No script schemes, and url(…) only to an element of this file.
     *
     * @pure
     */
    private static function safeValue(string $value): bool
    {
        $compact = strtolower(preg_replace('/[\x00-\x20]+/', replacement: '', subject: $value) ?? '');

        $unsafe = preg_match('/javascript:|vbscript:|data:|expression\(|behavior:|-moz-binding|@import|image-set\(|-webkit-image-set\(|\\\\/', $compact);

        if ($unsafe) {
            return false;
        }

        // Every url( must be url(#…) (also with quotes).
        $matches = [];
        preg_match_all('/url\(([^)]*)\)?/', $compact, $matches);

        foreach ($matches[1] ?? [] as $target) {
            if (! str_starts_with(trim($target, characters: '\'"'), '#')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a style is safe: no unsafe value, no markup.
     *
     * @pure
     */
    private static function safeCss(string $css): bool
    {
        $compact = strtolower(preg_replace('/[\x00-\x20]+/', replacement: '', subject: $css) ?? '');

        return self::safeValue($css) && ! preg_match('/<\/?[a-z]/i', $css) && ! preg_match('/@font-face|https?:|\/\//', $compact);
    }

    /**
     * SVG namespace, or none at all (a hand-written file without xmlns).
     *
     * @pure
     */
    private static function isSvgNamespace(DOMNode $element): bool
    {
        return null === $element->namespaceURI || self::SVG === $element->namespaceURI;
    }
}
