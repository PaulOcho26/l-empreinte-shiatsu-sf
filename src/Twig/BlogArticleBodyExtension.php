<?php

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class BlogArticleBodyExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('blog_article_body', [$this, 'renderBody']),
        ];
    }

    public function renderBody(string $html, string $title): string
    {
        $dom = new \DOMDocument();
        $dom->loadHTML(
            '<html><head><meta charset="UTF-8"></head><body>'.$html.'</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );

        $body = $dom->getElementsByTagName('body')->item(0);

        if (!$body instanceof \DOMElement) {
            return $html;
        }

        // Retire les blocs de texte vides hérités de WordPress.
        foreach (iterator_to_array($body->childNodes) as $node) {
            if (!$node instanceof \DOMElement
                || !in_array($node->tagName, ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)
                || $node->hasAttribute('id')
                || $node->hasAttribute('name')
                || $this->normalize($node->textContent) !== '') {
                continue;
            }

            foreach ($node->getElementsByTagName('*') as $child) {
                if ($child->tagName !== 'br') {
                    continue 2;
                }
            }

            $body->removeChild($node);
        }

        // Retire uniquement le titre initial s'il est identique à l'en-tête.
        foreach ($body->childNodes as $node) {
            if ($node instanceof \DOMComment
                || ($node instanceof \DOMText && $this->normalize($node->textContent) === '')) {
                continue;
            }

            if ($node instanceof \DOMElement
                && in_array($node->tagName, ['h1', 'h2', 'h3'], true)
                && !$node->hasAttribute('id')
                && !$node->hasAttribute('name')
                && $node->getElementsByTagName('*')->length === 0
                && $this->normalize($node->textContent) === $this->normalize($title)) {
                $body->removeChild($node);
            }

            break;
        }

        $result = '';
        foreach ($body->childNodes as $node) {
            $result .= $dom->saveHTML($node);
        }

        return $result;
    }

    private function normalize(string $text): string
    {
        return trim(preg_replace('/[\s\p{Z}]+/u', ' ', $text) ?? $text);
    }
}
