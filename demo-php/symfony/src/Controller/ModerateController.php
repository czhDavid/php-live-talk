<?php

declare(strict_types=1);

namespace App\Controller;

use App\Demo\SampleReviews;
use App\Form\ReviewSubmission;
use App\Form\ReviewType;
use App\Moderation\ModerationException;
use App\Moderation\ReviewModerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

final class ModerateController extends AbstractController
{
    #[Route('/', name: 'app_moderate', methods: ['GET', 'POST'])]
    public function __invoke(
        Request $request,
        ReviewModerator $moderator,
        SampleReviews $samples,
        #[MapQueryParameter] ?string $sample = null,
    ): Response {
        $submission = new ReviewSubmission(null !== $sample ? $samples->find($sample)?->text : null);
        $form = $this->createForm(ReviewType::class, $submission);
        $form->handleRequest($request);

        $outcome = null;
        $error = null;
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $outcome = $moderator->moderate((string) $submission->text);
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
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_BAD_GATEWAY));
    }
}
