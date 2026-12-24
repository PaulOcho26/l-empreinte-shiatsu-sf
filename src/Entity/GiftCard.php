<?php

namespace App\Entity;

use App\Enum\GiftCardStatus;
use App\Repository\GiftCardRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: GiftCardRepository::class)]
class GiftCard
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 50, unique: true)]
    private ?string $code = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2)]
    #[Assert\NotBlank(message: 'Saisissez un montant.')]
    #[Assert\Regex(
        pattern: '/\A(?!0+(?:[.,]0{1,2})?\z)[0-9]{1,8}(?:[.,][0-9]{1,2})?\z/',
        message: 'Saisissez un montant positif avec au maximum huit chiffres et deux décimales.',
    )]
    private ?string $amount = null;

    #[ORM\Column(type: Types::BIGINT)]
    private ?string $remainingAmountCents = null;


    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'Saisissez votre nom.')]
    #[Assert\Length(max: 120)]
    private ?string $purchaserName = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'Saisissez votre adresse e-mail.')]
    #[Assert\Email(message: 'Saisissez une adresse e-mail valide.')]
    #[Assert\Length(max: 254)]
    private ?string $purchaserEmail = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'Saisissez le nom du bénéficiaire.')]
    #[Assert\Length(max: 120)]
    private ?string $recipientName = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Assert\Length(max: 500)]
    private ?string $message = null;

    #[ORM\Column(length: 10, enumType: GiftCardStatus::class)]
    private GiftCardStatus $status = GiftCardStatus::AVAILABLE;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $expiresAt = null;

    #[ORM\ManyToOne(inversedBy: 'giftCards')]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $purchaser = null;

    // AJOUT : La relation vers le soin offert (nullable car montant libre possible)
    #[ORM\ManyToOne(inversedBy: 'giftCards')]
    private ?Treatment $treatment = null;

    #[ORM\Column]
    private bool $siDigital = true;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCode(): ?string
    {
        return $this->code;
    }

    public function setCode(string $code): static
    {
        $this->code = $code;
        return $this;
    }

    public function getAmount(): ?string
    {
        return $this->amount;
    }

    public function setAmount(?string $amount): static
    {
        $this->amount = $amount;
        return $this;
    }

    public function getAmountCents(): ?int
    {
        if ($this->amount === null || !preg_match('/\A([0-9]+)(?:\.([0-9]{1,2}))?\z/', $this->amount, $matches)) {
            return null;
        }

        return (int) $matches[1] * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    public function getRemainingAmountCents(): ?int
    {
        return $this->remainingAmountCents === null ? null : (int) $this->remainingAmountCents;
    }

    public function hasBeenDebited(): bool
    {
        $initial = $this->getAmountCents();
        $remaining = $this->getRemainingAmountCents();

        return $initial !== null && $remaining !== null && $remaining < $initial;
    }

    public function setRemainingAmountCents(int $cents): static
    {
        if ($cents < 0) {
            throw new \InvalidArgumentException('Le solde ne peut pas être négatif.');
        }

        $this->remainingAmountCents = (string) $cents;

        return $this;
    }

    public function getRecipientName(): ?string
    {
        return $this->recipientName;
    }

    public function setRecipientName(?string $recipientName): static
    {
        $this->recipientName = $recipientName;
        return $this;
    }

    public function getMessage(): ?string
    {
        return $this->message;
    }

    public function setMessage(?string $message): static
    {
        $this->message = $message;
        return $this;
    }

    public function getStatus(): GiftCardStatus
    {
        return $this->status;
    }

    public function setStatus(GiftCardStatus $status): void
    {
        $this->status = $status;
    }

    public function getEffectiveStatus(?\DateTimeImmutable $now = null): GiftCardStatus
    {
        if ($this->status === GiftCardStatus::AVAILABLE && $this->expiresAt !== null
            && $this->expiresAt <= ($now ?? new \DateTimeImmutable())) {
            return GiftCardStatus::EXPIRED;
        }

        return $this->status;
    }

    public function getPurchaserName(): ?string
    {
        return $this->purchaserName;
    }

    public function setPurchaserName(?string $purchaserName): void
    {
        $this->purchaserName = $purchaserName;
    }

    public function getPurchaserEmail(): ?string
    {
        return $this->purchaserEmail;
    }

    public function setPurchaserEmail(?string $purchaserEmail): void
    {
        $this->purchaserEmail = $purchaserEmail;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;
        return $this;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function setExpiresAt(?\DateTimeImmutable $expiresAt): static
    {
        $this->expiresAt = $expiresAt;
        return $this;
    }

    public function getPurchaser(): ?User
    {
        return $this->purchaser;
    }

    public function setPurchaser(?User $purchaser): static
    {
        $this->purchaser = $purchaser;
        return $this;
    }

    public function getTreatment(): ?Treatment
    {
        return $this->treatment;
    }

    public function setTreatment(?Treatment $treatment): static
    {
        $this->treatment = $treatment;
        return $this;
    }

    public function isSiDigital(): ?bool
    {
        return $this->siDigital;
    }

    public function setSiDigital(bool $siDigital): static
    {
        $this->siDigital = $siDigital;

        return $this;
    }
}
