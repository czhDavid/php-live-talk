<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<ChatSubmission>
 */
final class ChatType extends AbstractType
{
    private const string PROMPT_PREFIX = 'prompt_';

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

        // One submit button per suggested prompt: a click sends that prompt as the message, no JavaScript
        // (formnovalidate: the browser must not block it while the message field is empty).
        /** @var list<string> $prompts */
        $prompts = $options['suggested_prompts'];
        foreach ($prompts as $i => $prompt) {
            $builder->add(self::PROMPT_PREFIX.$i, SubmitType::class, ['label' => $prompt, 'attr' => ['class' => 'sample', 'formnovalidate' => true]]);
        }
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event) use ($prompts): void {
            $data = $event->getData();
            foreach ($prompts as $i => $prompt) {
                if (\is_array($data) && isset($data[self::PROMPT_PREFIX.$i])) {
                    $event->setData(['message' => $prompt] + $data);
                }
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => ChatSubmission::class, 'suggested_prompts' => []]);
        $resolver->setAllowedTypes('suggested_prompts', 'string[]');
    }

    public function getBlockPrefix(): string
    {
        return 'chat';
    }
}
