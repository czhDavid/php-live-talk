<?php

declare(strict_types=1);

namespace App\Form;

use App\Moderation\HumanReview\HumanRuleDecision;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The human moderator's decision on a pending review, with the same rules as `app:resolve-review`:
 * either a decision for every borderline rule ("Resolve rule by rule"), or the whole review
 * approved or rejected. Reviews without per-rule decisions (a suspicious guardrail result, a
 * final-pass disagreement without borderline rules) get no rule fields and can only be decided
 * as a whole.
 *
 * The pressed button picks the kind of decision, so no JavaScript is needed to switch modes:
 * only "Resolve rule by rule" validates the rule fields, and approve/reject ignore them.
 *
 * @extends AbstractType<ResolveReviewSubmission>
 */
final class ResolveReviewType extends AbstractType
{
    public const string DECIDE_RULES = 'decide_rules';
    public const string APPROVE = 'approve';
    public const string REJECT = 'reject';

    private const string PER_RULE_GROUP = 'per_rule';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // Already checked as string[] by configureOptions(); narrowed here for the type checker.
        $borderlineRules = \is_array($options['borderline_rules']) ? array_filter($options['borderline_rules'], \is_string(...)) : [];

        if ([] !== $borderlineRules) {
            $rules = $builder->create('rules', FormType::class, ['label' => false]);
            foreach ($borderlineRules as $ruleId) {
                $rules->add($ruleId, EnumType::class, [
                    'class' => HumanRuleDecision::class,
                    'expanded' => true,
                    'required' => false,
                    'placeholder' => false,
                    'label' => $ruleId,
                    'choice_label' => static fn (HumanRuleDecision $decision): string => match ($decision) {
                        HumanRuleDecision::Violated => 'Violated',
                        HumanRuleDecision::Clear => 'Clear',
                    },
                    'constraints' => [new Assert\NotNull(
                        message: \sprintf('Decide %s, or approve or reject the whole review.', $ruleId),
                        groups: [self::PER_RULE_GROUP],
                    )],
                ]);
            }
            $builder
                ->add($rules)
                ->add(self::DECIDE_RULES, SubmitType::class, [
                    'label' => 'Resolve rule by rule',
                    'validation_groups' => ['Default', self::PER_RULE_GROUP],
                ]);
        }

        $builder
            ->add('note', TextareaType::class, [
                'label' => 'Note (optional)',
                'required' => false,
                'attr' => ['rows' => 2, 'maxlength' => ResolveReviewSubmission::NOTE_MAX_LENGTH],
            ])
            ->add(self::APPROVE, SubmitType::class, ['label' => 'Approve whole review', 'validation_groups' => ['Default']])
            ->add(self::REJECT, SubmitType::class, ['label' => 'Reject whole review', 'validation_groups' => ['Default']]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefaults(['data_class' => ResolveReviewSubmission::class, 'borderline_rules' => []])
            ->setAllowedTypes('borderline_rules', 'string[]');
    }

    public function getBlockPrefix(): string
    {
        return 'resolve';
    }
}
