<?php

namespace App\Service\GiftCard;

use App\Entity\GiftCard;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

final class GiftCardPdf
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        #[Autowire('%env(GIFT_CARD_PYTHON_BINARY)%')]
        private readonly string $pythonBinary = '/usr/bin/python3',
    ) {
    }

    public function render(GiftCard $card, bool $withWatermark = true): string
    {
        $data = json_encode([
            'recipient' => preg_replace_callback(
                '/(?<![\p{L}\p{M}])\p{Lu}[\p{Lu}\p{M}]+(?![\p{L}\p{M}])/u',
                static fn (array $match): string => mb_convert_case($match[0], MB_CASE_TITLE, 'UTF-8'),
                $card->getRecipientName(),
            ),
            'message' => $card->getMessage(),
            'amount' => $card->getAmount(),
            'code' => $card->getCode(),
            'expires' => \IntlDateFormatter::formatObject($card->getExpiresAt(), 'd MMMM y', 'fr_FR'),
            'watermark' => $withWatermark,
        ], JSON_THROW_ON_ERROR);

        $process = new Process([$this->pythonBinary, $this->projectDir.'/src/Service/GiftCard/render_pdf.py']);
        $process->setInput($data);
        $process->setTimeout(30);
        $process->mustRun();

        return $process->getOutput();
    }
}
