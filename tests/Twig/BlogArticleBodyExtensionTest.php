<?php

namespace App\Tests\Twig;

use App\Twig\BlogArticleBodyExtension;
use PHPUnit\Framework\TestCase;

final class BlogArticleBodyExtensionTest extends TestCase
{
    public function testRemovesDuplicateTitleAndEmptyBlocks(): void
    {
        $result = (new BlogArticleBodyExtension())->renderBody(
            '<h1>Énergie Métal </h1><p>Introduction</p><h3> </h3><p>&nbsp;</p><h2>Respiration</h2>',
            'Énergie Métal'
        );

        self::assertStringNotContainsString('<h1>', $result);
        self::assertStringNotContainsString('<h3>', $result);
        self::assertStringNotContainsString('&nbsp;', $result);
        self::assertStringContainsString('<p>Introduction</p>', $result);
        self::assertStringContainsString('<h2>Respiration</h2>', $result);
    }

    public function testPreservesContentAndMedia(): void
    {
        $result = (new BlogArticleBodyExtension())->renderBody(
            '<h1>Autre titre</h1><p><img src="/images/blog/photo.png"></p><p><a href="/soins">Les soins</a></p>',
            'Énergie Métal'
        );

        self::assertStringContainsString('<h1>Autre titre</h1>', $result);
        self::assertStringContainsString('src="/images/blog/photo.png"', $result);
        self::assertStringContainsString('href="/soins"', $result);
    }

    public function testPreservesAnchors(): void
    {
        $result = (new BlogArticleBodyExtension())->renderBody(
            '<h1 id="titre">Métal</h1><p id="repere"></p>',
            'Métal'
        );

        self::assertStringContainsString('id="titre"', $result);
        self::assertStringContainsString('id="repere"', $result);
    }
}
