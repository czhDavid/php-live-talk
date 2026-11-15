<?php

declare(strict_types=1);

namespace App\Controller;

use App\Form\ResolveReviewSubmission;
use App\Form\ResolveReviewType;
use App\Moderation\BorderlineRule;
use App\Moderation\EscalationReason;
use App\Moderation\HumanReview\PendingReview;
use App\Moderation\HumanReview\PendingReviewException;
use App\Moderation\ModerationException;
use App\Moderation\ReviewModerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\ClickableInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PendingReviewsController extends AbstractController
{
    public function __construct(
        private readonly ReviewModerator $moderator,
    ) {
    }

    #[Route('/pending', name: 'app_pending_reviews', methods: ['GET'])]
    public function list(): Response
    {
        return $this->render('pending/index.html.twig', ['pending' => $this->moderator->pendingReviews()]);
    }

    #[Route('/pending/{id}', name: 'app_pending_review', methods: ['GET', 'POST'])]
    public function resolve(string $id, Request $request): Response
    {
        $pending = $this->find($id);
        if (null === $pending) {
            return $this->render('pending/gone.html.twig', ['id' => $id], new Response(status: Response::HTTP_NOT_FOUND));
        }

        $submission = new ResolveReviewSubmission();
        $form = $this->createForm(ResolveReviewType::class, $submission, [
            'borderline_rules' => self::perRuleDecidable($pending),
        ]);
        $form->handleRequest($request);

        $error = null;
        $status = Response::HTTP_OK;
        if ($form->isSubmitted() && !$form->isValid()) {
            $status = Response::HTTP_UNPROCESSABLE_ENTITY;
        } elseif ($form->isSubmitted() && null !== $action = self::pressedAction($form)) {
            try {
                $verdict = $this->moderator->resolve($id, $submission->toDecision($action));

                return $this->render('pending/show.html.twig', ['outcome' => $verdict, 'review' => $pending->review, 'form' => null, 'error' => null]);
            } catch (PendingReviewException $e) {
                [$error, $status] = [$e->getMessage(), Response::HTTP_CONFLICT];
            } catch (ModerationException $e) {
                [$error, $status] = [\sprintf('The final pass failed, so the review is still pending: %s', $e->getMessage()), Response::HTTP_BAD_GATEWAY];
            }
        }

        return $this->render('pending/show.html.twig', [
            'outcome' => $pending,
            'review' => $pending->review,
            'form' => $form,
            'error' => $error,
        ], new Response(status: $status));
    }

    /**
     * @param FormInterface<ResolveReviewSubmission> $form
     */
    private static function pressedAction(FormInterface $form): ?string
    {
        foreach ([ResolveReviewType::DECIDE_RULES, ResolveReviewType::APPROVE, ResolveReviewType::REJECT] as $action) {
            if ($form->has($action) && ($button = $form->get($action)) instanceof ClickableInterface && $button->isClicked()) {
                return $action;
            }
        }

        return null;
    }

    private function find(string $id): ?PendingReview
    {
        foreach ($this->moderator->pendingReviews() as $pending) {
            if ($pending->id === $id) {
                return $pending;
            }
        }

        return null;
    }

    /**
     * The rules a human may decide one by one; a suspicious review is decided only as a whole.
     *
     * @return list<string>
     */
    private static function perRuleDecidable(PendingReview $pending): array
    {
        if (EscalationReason::GuardrailSuspicious === $pending->reason) {
            return [];
        }

        return array_map(static fn (BorderlineRule $rule): string => $rule->ruleId, $pending->borderline);
    }
}
