<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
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

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(GiftCard $card, string $action, ?string $actor, ?string $reference = null)
    {
        $this->card = $card;
        $this->action = $action;
        $this->actor = $actor;
        $this->reference = $reference;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getAction(): string { return $this->action; }
    public function getActor(): ?string { return $this->actor; }
    public function getReference(): ?string { return $this->reference; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
