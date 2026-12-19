<?php

namespace App\Controller;

use App\Entity\Article;
use App\Repository\ArticleRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/blog')]
final class BlogController extends AbstractController
{
    #[Route('', name: 'app_blog_index', methods: ['GET'])]
    public function index(ArticleRepository $repo): Response
    {
        return $this->render('blog/index.html.twig', [
            'articles' => $repo->findBy([
                'section' => Article::SECTION_BLOG,
                'isPublished' => true,
            ], ['createdAt' => 'DESC']),
        ]);
    }

    #[Route('/{slug}', name: 'app_blog_show', methods: ['GET'])]
    public function show(string $slug, ArticleRepository $repo): Response
    {
        $article = $repo->findOneBy([
            'slug' => $slug,
            'section' => Article::SECTION_BLOG,
            'isPublished' => true,
        ]);

        if (!$article) {
            throw $this->createNotFoundException();
        }

        return $this->render('blog/show.html.twig', ['article' => $article]);
    }
}
