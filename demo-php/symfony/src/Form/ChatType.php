<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<ChatSubmission>
 */
final class ChatType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('message', TextareaType::class, [
                'label' => 'Your message',
                'attr' => [
                    'rows' => 2,
                    'maxlength' => ChatSubmission::MAX_LENGTH,
                    'placeholder' => 'Ask the shop assistant…',
                ],
            ])
            ->add('send', SubmitType::class, ['label' => 'Send']);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => ChatSubmission::class]);
    }

    public function getBlockPrefix(): string
    {
        return 'chat';
    }
}
