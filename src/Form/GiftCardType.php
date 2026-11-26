<?php

namespace App\Form;

use App\Entity\GiftCard;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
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
    }
}
