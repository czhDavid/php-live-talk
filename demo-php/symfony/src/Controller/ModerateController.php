<?php

declare(strict_types=1);

namespace App\Controller;

use App\Demo\SampleReviews;
use App\Form\ReviewSubmission;
use App\Form\ReviewType;
use App\Moderation\Enum\RuleEngine;
use App\Moderation\ModerationException;
use App\Moderation\ReviewModerators;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The moderate page, once per rule engine: `/` checks the rules with the Claude rule agents,
 * `/laya` with the Laya decision model. Everything else on the page and in the pipeline is the same.
 */
final class ModerateController extends AbstractController
{
    #[Route('/', name: 'app_moderate', defaults: ['engine' => RuleEngine::Agents->value], methods: ['GET', 'POST'])]
    #[Route('/laya', name: 'app_moderate_laya', defaults: ['engine' => RuleEngine::Laya->value], methods: ['GET', 'POST'])]
    public function __invoke(
        Request $request,
        RuleEngine $engine,
        ReviewModerators $moderators,
        SampleReviews $samples,
        #[MapQueryParameter] ?string $sample = null,
        #[MapQueryParameter] ?string $text = null,
    ): Response {
        // `text` carries the current review over when switching between the two engines.
        $submission = new ReviewSubmission(null !== $sample ? $samples->find($sample)?->text : $text);
        $form = $this->createForm(ReviewType::class, $submission);
        $form->handleRequest($request);

        $outcome = null;
        $error = null;
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $outcome = $moderators->for($engine)->moderate((string) $submission->text);
            } catch (ModerationException $e) {
                $error = $e->getMessage();
            }
        }

        return $this->render('moderate/index.html.twig', [
            'form' => $form,
            'review' => $submission->text,
            'outcome' => $outcome,
            'samples' => $samples->all(),
            'error' => $error,
            'engine' => $engine,
            // Route per engine, for the engine switch; the current one is the form's and samples' target.
            'engine_routes' => [
                RuleEngine::Agents->value => 'app_moderate',
                RuleEngine::Laya->value => 'app_moderate_laya',
            ],
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_BAD_GATEWAY));
    }
}
