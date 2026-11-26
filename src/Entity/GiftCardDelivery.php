<?php

namespace App\Entity;

use App\Enum\GiftCardDeliveryStatus as Status;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class GiftCardDelivery
{
    #[ORM\Id]
    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private GiftCard $card;

    /** @var resource|null */
    #[ORM\Column(type: Types::BLOB, nullable: true)]
    private $pdf = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $generatedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $generationFailedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $sentAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $sendFailedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $retryQueuedAt = null;

    public function getRetryQueuedAt(): ?\DateTimeImmutable { return $this->retryQueuedAt; }
    public function getGeneratedAt(): ?\DateTimeImmutable { return $this->generatedAt; }
    public function getGenerationFailedAt(): ?\DateTimeImmutable { return $this->generationFailedAt; }
    public function getSentAt(): ?\DateTimeImmutable { return $this->sentAt; }
    public function getSendFailedAt(): ?\DateTimeImmutable { return $this->sendFailedAt; }
    public function markRetryQueued(): void { $this->retryQueuedAt = new \DateTimeImmutable(); }
    public function clearRetryQueued(): void { $this->retryQueuedAt = null; }

    public function __construct(GiftCard $card)
    {
        $this->card = $card;
    }

    public function getGenerationStatus(): Status
    {
        return $this->generatedAt !== null ? Status::COMPLETED : ($this->generationFailedAt !== null ? Status::FAILED : Status::PENDING);
    }

    public function getSendStatus(): Status
    {
        return $this->sentAt !== null ? Status::COMPLETED : ($this->sendFailedAt !== null ? Status::FAILED : Status::PENDING);
    }

    public function getPdf(): ?string
    {
        if ($this->pdf === null) {
            return null;
        }
        $contents = stream_get_contents($this->pdf, offset: 0);
        if ($contents === false) {
            throw new \RuntimeException('Le PDF conservé est illisible.');
        }

        return $contents;
    }

    public function recordPdf(string $contents): void
    {
        if ($this->pdf !== null) {
            throw new \LogicException('Un PDF de référence existe déjà.');
        }
        if (!str_starts_with($contents, '%PDF-')) {
            throw new \RuntimeException('Le rendu ne contient pas un PDF valide.');
        }
        $stream = fopen('php://memory', 'w+b');
        if ($stream === false || fwrite($stream, $contents) !== strlen($contents) || !rewind($stream)) {
            throw new \RuntimeException('Le PDF de référence n’a pas pu être préparé.');
        }

        $this->pdf = $stream;
        $this->generatedAt = new \DateTimeImmutable();
    }

    public function recordGenerationFailure(): void
    {
        $this->generationFailedAt = new \DateTimeImmutable();
    }

    public function recordSent(): void
    {
        $this->sentAt = new \DateTimeImmutable();
    }

    public function recordSendFailure(): void
    {
        $this->sendFailedAt = new \DateTimeImmutable();
    }
}
