<?php

namespace App\Entity;

use App\Enum\GiftCardPaymentStatus;
use App\Enum\GiftCardStatus;
use App\Enum\StripeMode;
use App\Repository\PaymentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: PaymentRepository::class)]
class Payment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2)]
    private ?string $amount = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $stripeId = null;

    #[ORM\Column(length: 50)]
    private ?string $status = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\ManyToOne(inversedBy: 'payments')]
    #[ORM\JoinColumn(nullable: true)]
    private ?User $payer = null;

    #[ORM\Column(length: 32, unique: true, nullable: true)]
    private ?string $giftCardRequestKey = null;

    #[ORM\Column(length: 4, nullable: true, enumType: StripeMode::class, updatable: false)]
    private ?StripeMode $stripeMode = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $expectedAmountCents = null;

    /** @var array{purchaserName: string, purchaserEmail: string, recipientName: string, message: ?string}|null */
    #[ORM\Column(type: Types::JSONB, nullable: true)]
    private ?array $giftCardDetails = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: true)]
    private ?GiftCard $giftCard = null;

    #[ORM\Column(length: 255, unique: true, nullable: true)]
    private ?string $stripeCheckoutSessionId = null;

    #[ORM\Column(length: 255, unique: true, nullable: true)]
    private ?string $stripePaymentIntentId = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $checkoutStartedAt = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $refundAttemptKey = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $refundStartedAt = null;

    #[ORM\Column(length: 255, unique: true, nullable: true)]
    private ?string $stripeRefundId = null;

    #[ORM\Column(length: 10, nullable: true, enumType: GiftCardStatus::class)]
    private ?GiftCardStatus $previousCardStatus = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $partialRefundObservedAt = null;

    /** @var array<string, array{amount: int, status: string}>|null */
    #[ORM\Column(type: Types::JSONB, nullable: true)]
    private ?array $stripeRefunds = null;

    public function getStripeRefunds(): array
    {
        return $this->stripeRefunds ?? [];
    }

    public function recordStripeRefunds(array $refunds): void
    {
        $this->stripeRefunds = $refunds === [] ? null : $refunds;
    }

    public function getSucceededRefundCents(): int
    {
        return $this->refundCents(['succeeded']);
    }

    public function getPendingRefundCents(): int
    {
        return $this->refundCents(['pending', 'requires_action']);
    }

    private function refundCents(array $statuses): int
    {
        $cents = 0;
        foreach ($this->getStripeRefunds() as $refund) {
            if (in_array($refund['status'], $statuses, true)) {
                $cents += $refund['amount'];
            }
        }

        return $cents;
    }

    public function hasRefundHold(): bool
    {
        return $this->refundAttemptKey !== null
            || $this->getSucceededRefundCents() > 0
            || $this->getPendingRefundCents() > 0
            || $this->hasUnresolvedHistoricalRefund();
    }

    public function hasUnresolvedHistoricalRefund(): bool
    {
        return $this->stripeRefunds === null && $this->partialRefundObservedAt !== null;
    }

    public function clearRefundAttempt(): void
    {
        $this->refundAttemptKey = null;
        $this->refundStartedAt = null;
        $this->stripeRefundId = null;
        $this->previousCardStatus = null;
    }

    public function getPartialRefundObservedAt(): ?\DateTimeImmutable { return $this->partialRefundObservedAt; }

    public function recordPartialRefund(): void
    {
        $this->partialRefundObservedAt ??= new \DateTimeImmutable();
    }

    public function getRefundAttemptKey(): ?string { return $this->refundAttemptKey; }
    public function getRefundStartedAt(): ?\DateTimeImmutable { return $this->refundStartedAt; }
    public function getStripeRefundId(): ?string { return $this->stripeRefundId; }
    public function getPreviousCardStatus(): ?GiftCardStatus { return $this->previousCardStatus; }

    public function startRefund(GiftCardStatus $previousStatus): void
    {
        $this->refundAttemptKey = bin2hex(random_bytes(16));
        $this->refundStartedAt = new \DateTimeImmutable();
        $this->stripeRefundId = null;
        $this->previousCardStatus = $previousStatus;
    }

    public function setStripeRefundId(string $id): void { $this->stripeRefundId = $id; }

    public function getStripeCheckoutSessionId(): ?string { return $this->stripeCheckoutSessionId; }
    public function setStripeCheckoutSessionId(string $id): void { $this->stripeCheckoutSessionId = $id; }
    public function getStripePaymentIntentId(): ?string { return $this->stripePaymentIntentId; }
    public function setStripePaymentIntentId(string $id): void { $this->stripePaymentIntentId = $id; }
    public function getCheckoutStartedAt(): ?\DateTimeImmutable { return $this->checkoutStartedAt; }
    public function markCheckoutStarted(\DateTimeImmutable $at): void { $this->checkoutStartedAt ??= $at; }
    public function setGiftCard(GiftCard $card): void { $this->giftCard = $card; }

    public function getGiftCardRequestKey(): ?string { return $this->giftCardRequestKey; }
    public function getStripeMode(): ?StripeMode { return $this->stripeMode; }
    public function getExpectedAmountCents(): ?int { return $this->expectedAmountCents; }
    public function getGiftCardDetails(): ?array { return $this->giftCardDetails; }
    public function getGiftCard(): ?GiftCard { return $this->giftCard; }

    public function getGiftCardPaymentStatus(): ?GiftCardPaymentStatus
    {
        return $this->giftCardRequestKey === null ? null : GiftCardPaymentStatus::from($this->status);
    }

    public function getId(): ?int { return $this->id; }

    public function getAmount(): ?string { return $this->amount; }
    public function setAmount(string $amount): static { $this->amount = $amount; return $this; }

    public function getStripeId(): ?string { return $this->stripeId; }
    public function setStripeId(?string $stripeId): static { $this->stripeId = $stripeId; return $this; }

    public function getStatus(): ?string { return $this->status; }
    public function setStatus(string $status): static { $this->status = $status; return $this; }

    public function getCreatedAt(): ?\DateTimeImmutable { return $this->createdAt; }
    public function setCreatedAt(\DateTimeImmutable $createdAt): static { $this->createdAt = $createdAt; return $this; }

    public function getPayer(): ?User { return $this->payer; }
    public function setPayer(?User $payer): static { $this->payer = $payer; return $this; }
}