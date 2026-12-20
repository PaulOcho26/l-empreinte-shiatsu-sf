<?php

namespace App\Tests\Twig;

use App\Twig\ArticleExcerptExtension;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class ArticleExcerptExtensionTest extends TestCase
{
    public function testReadableExcerpt(): void
    {
        $filter = new ArticleExcerptExtension();

        self::assertSame(
            "L'élément Eau Reins et Vessie Saison : Hiver",
            $filter->excerpt(
                '<h1>Reins &amp; Vessie</h1><p>L&#039;élément Eau</p><p>Reins et Vessie<br>Saison :&nbsp;Hiver</p>',
                'Reins & Vessie'
            )
        );
    }

    public function testTruncation(): void
    {
        $filter = new ArticleExcerptExtension();

        self::assertSame(
            'Bonjour à toutes…',
            $filter->excerpt('<p>Bonjour à toutes et tous.</p>', '', 16)
        );

        self::assertSame('Qigong', $filter->excerpt('<p>Qigong</p>', 'Qi'));
    }

    public function testTwigEscapesTheResult(): void
    {
        $twig = new Environment(
            new ArrayLoader(['test' => '{{ content|article_excerpt }}']),
            ['autoescape' => 'html']
        );

        $twig->addExtension(new ArticleExcerptExtension());

        self::assertSame(
            '&lt;img src=x&gt;',
            $twig->render('test', [
                'content' => '<script>alert(1)</script><p>&lt;img src=x&gt;</p>',
            ])
        );
    }
}
