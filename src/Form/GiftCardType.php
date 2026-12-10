<?php

namespace App\Form;

use App\Entity\GiftCard;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Validator\Constraints\IsTrue;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class GiftCardType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('requestKey', HiddenType::class, [
                'mapped' => false,
                'data' => $options['request_key'],
            ])
            ->add('termsVersion', HiddenType::class, [
                'mapped' => false,
                'data' => $options['terms_version'],
                'constraints' => [
                    new \Symfony\Component\Validator\Constraints\NotBlank(),
                    new \Symfony\Component\Validator\Constraints\EqualTo(
                        value: $options['terms_version'],
                        message: 'Les conditions de vente ont changé. Veuillez les relire.',
                    ),
                ],
            ])
            ->add('termsAccepted', CheckboxType::class, [
                'mapped' => false,
                'required' => true,
                'label' => 'J’ai lu et j’accepte les conditions générales de vente.',
                'constraints' => [
                    new IsTrue(message: 'Vous devez accepter les conditions générales de vente.'),
                ],
            ])
            ->add('amount', TextType::class, [
                'label' => 'Montant en euros',
                'attr' => ['inputmode' => 'decimal', 'placeholder' => '60,00', 'maxlength' => 11],
            ])
            ->add('purchaserName', TextType::class, [
                'label' => 'Votre nom',
                'attr' => ['autocomplete' => 'name', 'maxlength' => 120],
            ])
            ->add('purchaserEmail', EmailType::class, [
                'label' => 'Votre adresse e-mail',
                'attr' => ['autocomplete' => 'email', 'maxlength' => 254],
            ])
            ->add('recipientName', TextType::class, [
                'label' => 'Nom du bénéficiaire',
                'attr' => ['maxlength' => 120],
            ])
            ->add('message', TextareaType::class, [
                'label' => 'Votre message (facultatif)',
                'required' => false,
                'attr' => ['maxlength' => 500, 'rows' => 4],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => GiftCard::class, 'request_key' => null]);
        $resolver->setAllowedTypes('request_key', ['null', 'string']);
        $resolver->setRequired('terms_version');
        $resolver->setAllowedTypes('terms_version', 'string');
    }
}
