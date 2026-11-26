<?php

namespace App\Tests\GiftCard;

use App\Entity\GiftCard;
use App\Service\GiftCard\GiftCardPdf;
use PHPUnit\Framework\TestCase;

final class GiftCardPdfTest extends TestCase
{
    public function testRendersAnIssuedCardAsPdf(): void
    {
        $card = (new GiftCard())
            ->setRecipientName('Éléonore & Louis')
            ->setMessage('Un moment pour vous deux.')
            ->setAmount('85.50')
            ->setCode('0123456789ABCDEF0123456789ABCDEF')
            ->setExpiresAt(new \DateTimeImmutable('2027-11-24'));

        $pdf = new GiftCardPdf(dirname(__DIR__, 2));

        self::assertStringStartsWith('%PDF-', $pdf->render($card));
    }
}
