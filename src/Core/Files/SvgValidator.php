<?php

declare(strict_types=1);

namespace Zara\Core\Files;

use DOMDocument;
use DOMElement;

final class SvgValidator
{
    private const SVG_NAMESPACE = 'http://www.w3.org/2000/svg';

    /** @var list<string> */
    private const FORBIDDEN_ELEMENTS = [
        'animate',
        'animateMotion',
        'animateTransform',
        'audio',
        'embed',
        'foreignObject',
        'iframe',
        'object',
        'script',
        'set',
        'video',
    ];

    public function isSafe(string $contents): bool
    {
        if (!class_exists(DOMDocument::class) || !function_exists('libxml_use_internal_errors')) {
            return false;
        }

        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $contents) === 1) {
            return false;
        }

        $previousErrorMode = libxml_use_internal_errors(true);

        try {
            $document = new DOMDocument();
            $document->resolveExternals = false;
            $document->substituteEntities = false;
            $document->validateOnParse = false;

            if (!$document->loadXML($contents, LIBXML_NONET | LIBXML_COMPACT)) {
                return false;
            }

            $root = $document->documentElement;
            if (
                $document->doctype !== null
                || !$root instanceof DOMElement
                || $root->localName !== 'svg'
                || $root->namespaceURI !== self::SVG_NAMESPACE
            ) {
                return false;
            }

            foreach ($document->childNodes as $child) {
                if ($child->nodeType === XML_PI_NODE) {
                    return false;
                }
            }

            foreach ($document->getElementsByTagName('*') as $element) {
                if (!$element instanceof DOMElement || $element->namespaceURI !== self::SVG_NAMESPACE) {
                    return false;
                }

                if (in_array($element->localName, self::FORBIDDEN_ELEMENTS, true)) {
                    return false;
                }

                foreach ($element->attributes as $attribute) {
                    $name = strtolower($attribute->nodeName);
                    $value = trim($attribute->nodeValue ?? '');

                    if (str_starts_with($name, 'on') || $name === 'xml:base') {
                        return false;
                    }

                    if (in_array($name, ['href', 'xlink:href'], true) && !$this->isLocalReference($value)) {
                        return false;
                    }

                    if (
                        in_array($name, ['src', 'srcset', 'poster', 'data'], true)
                        && $value !== ''
                    ) {
                        return false;
                    }

                    if ($name === 'style' && !$this->isSafeCss($value)) {
                        return false;
                    }

                    if (preg_match('/url\s*\(/i', $value) === 1 && !$this->isSafeCss($value)) {
                        return false;
                    }
                }

                if ($element->localName === 'style' && !$this->isSafeCss($element->textContent ?? '')) {
                    return false;
                }
            }

            return true;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrorMode);
        }
    }

    private function isLocalReference(string $value): bool
    {
        return preg_match('/^#[A-Za-z_][A-Za-z0-9_.:-]*$/D', $value) === 1;
    }

    private function isSafeCss(string $css): bool
    {
        if (str_contains($css, '\\') || preg_match('/@import|expression\s*\(/i', $css) === 1) {
            return false;
        }

        $withoutLocalReferences = preg_replace(
            '/url\(\s*(["\']?)\s*#[A-Za-z_][A-Za-z0-9_.:-]*\s*\1\s*\)/i',
            '',
            $css,
        );

        return $withoutLocalReferences !== null
            && preg_match('/url\s*\(/i', $withoutLocalReferences) !== 1;
    }
}
