<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table]
#[ORM\UniqueConstraint(name: 'uniq_gift_card_operation_request', columns: ['card_id', 'request_key'])]
#[ORM\Index(name: 'idx_gift_card_operation_history', columns: ['card_id', 'created_at', 'id'])]
class GiftCardOperation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private GiftCard $card;

    #[ORM\Column(length: 80)]
    private string $action;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $actor;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $reference;

    #[ORM\Column(name: 'amount_cents', type: 'bigint', nullable: true)]
    private ?string $amountCents = null;

    #[ORM\Column(name: 'balance_after_cents', type: 'bigint', nullable: true)]
    private ?string $balanceAfterCents = null;

    #[ORM\Column(name: 'request_key', length: 32, nullable: true)]
    private ?string $requestKey = null;


    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        GiftCard $card,
        string $action,
        ?string $actor,
        ?string $reference = null,
        ?int $amountCents = null,
        ?int $balanceAfterCents = null,
        ?string $requestKey = null
    ) {
        if (($amountCents === null) !== ($balanceAfterCents === null)) {
            throw new \InvalidArgumentException('Le montant et le solde doivent être renseignés ensemble.');
        }
        if ($amountCents !== null && $amountCents <= 0) {
            throw new \InvalidArgumentException('Le montant débité doit être positif.');
        }
        if ($balanceAfterCents !== null && $balanceAfterCents < 0) {
            throw new \InvalidArgumentException('Le solde ne peut pas être négatif.');
        }
        if ($requestKey !== null && !preg_match('/\A[a-f0-9]{32}\z/', $requestKey)) {
            throw new \InvalidArgumentException('Clé de requête invalide.');
        }

        $this->card = $card;
        $this->action = $action;
        $this->actor = $actor;
        $this->reference = $reference;
        $this->amountCents = $amountCents === null ? null : (string) $amountCents;
        $this->balanceAfterCents = $balanceAfterCents === null ? null : (string) $balanceAfterCents;
        $this->requestKey = $requestKey;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getAction(): string { return $this->action; }
    public function getActor(): ?string { return $this->actor; }
    public function getReference(): ?string { return $this->reference; }

    public function getAmountCents(): ?int
    {
        return $this->amountCents === null ? null : (int) $this->amountCents;
    }

    public function getBalanceAfterCents(): ?int
    {
        return $this->balanceAfterCents === null ? null : (int) $this->balanceAfterCents;
    }

    public function getRequestKey(): ?string
    {
        return $this->requestKey;
    }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
