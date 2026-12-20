<?php

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class ArticleExcerptExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('article_excerpt', [$this, 'excerpt']),
        ];
    }

    public function excerpt(string $html, string $title = '', int $limit = 220): string
    {
        $dom = new \DOMDocument();
        $dom->loadHTML(
            '<html><head><meta charset="UTF-8"></head><body>'.$html.'</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );

        $body = $dom->getElementsByTagName('body')->item(0);
        $text = $this->normalize($body ? $this->extractText($body) : '');
        $title = $this->normalize($title);

        if ($title !== '') {
            if ($text === $title) {
                return '';
            }

            if (str_starts_with($text, $title.' ')) {
                $text = trim(substr($text, strlen($title)));
            }
        }

        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        $preview = mb_substr($text, 0, $limit + 1);
        $space = mb_strrpos($preview, ' ');

        return rtrim(mb_substr($preview, 0, $space ?: $limit)).'…';
    }

    private function extractText(\DOMNode $node): string
    {
        if ($node instanceof \DOMText) {
            return $node->nodeValue ?? '';
        }

        $tag = strtolower($node->nodeName);

        if (in_array($tag, ['script', 'style', 'template', 'noscript'], true)) {
            return '';
        }

        $block = in_array($tag, [
            'p', 'div', 'section', 'article', 'li', 'ul', 'ol',
            'br', 'hr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
            'blockquote', 'figure', 'figcaption', 'td', 'th', 'tr',
        ], true);

        $text = '';

        foreach ($node->childNodes as $child) {
            $text .= $this->extractText($child);
        }

        return $block ? ' '.$text.' ' : $text;
    }

    private function normalize(string $text): string
    {
        return trim(preg_replace('/[\p{Z}\s]+/u', ' ', $text) ?? '');
    }
}
