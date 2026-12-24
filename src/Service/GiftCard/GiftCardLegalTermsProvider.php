<?php

namespace App\Service\GiftCard;

use App\Service\GiftCard\Stripe\StripeConfiguration;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class GiftCardLegalTermsProvider
{
    public function __construct(
        private readonly StripeConfiguration $stripe,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        #[Autowire('%env(default::GIFT_CARD_LIVE_TERMS_FILE)%')]
        private readonly ?string $liveTermsFile = null,
        #[Autowire('%env(default::GIFT_CARD_LIVE_LEGAL_DIR)%')]
        private readonly ?string $liveLegalDir = null,
    ) {
    }

    public function read(string $document): string|false
    {
        $live = $this->stripe->mode->isLive();

        $filename = match ($document) {
            'cgv' => $live ? 'cgv-publiees.txt' : 'cgv-projet.txt',
            'mentions-legales' => $live
                ? 'mentions-legales-publiees.txt'
                : 'mentions-legales-projet.txt',
            'confidentialite' => $live
                ? 'confidentialite-publiee.txt'
                : 'confidentialite-projet.txt',
        };

        $directory = $live && $this->liveLegalDir
            ? $this->liveLegalDir
            : $this->projectDir.'/docs/cartes-cadeaux';

        $file = rtrim($directory, '/').'/'.$filename;

        if ($live && $document === 'cgv' && $this->liveTermsFile) {
            $file = $this->liveTermsFile;
        }

        $content = is_readable($file) ? file_get_contents($file) : false;

        if ($content === false || trim($content) === '') {
            return false;
        }

        if ($live && str_contains($content, 'NON PUBLIABLE EN L')) {
            return false;
        }

        return $content;
    }
}
