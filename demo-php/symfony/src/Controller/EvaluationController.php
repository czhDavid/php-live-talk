<?php

declare(strict_types=1);

namespace App\Controller;

use App\Evaluation\Report\Disagreement;
use App\Evaluation\Report\DisagreementQuery;
use App\Evaluation\Report\ReportedOutcome;
use App\Evaluation\Report\SavedRun;
use App\Evaluation\Report\SavedRuns;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Browses the saved evaluation runs (written by `app:evaluate`). Read-only.
 *
 * Review texts come from the git-ignored reports in var/, so real answers only ever show on this
 * local page.
 */
final class EvaluationController extends AbstractController
{
    public function __construct(
        private readonly SavedRuns $runs,
    ) {
    }

    #[Route('/evaluation', name: 'app_evaluation_runs', methods: ['GET'])]
    public function list(): Response
    {
        return $this->render('evaluation/index.html.twig', ['runs' => $this->runs->all()]);
    }

    #[Route('/evaluation/{runId}', name: 'app_evaluation_run', requirements: ['runId' => '[\w-]+'], methods: ['GET'])]
    public function show(string $runId, #[MapQueryString] DisagreementQuery $query = new DisagreementQuery()): Response
    {
        $run = $this->find($runId);

        return $this->render('evaluation/show.html.twig', [
            'run' => $run,
            'kinds' => Disagreement::cases(),
            'kind' => $query->kind,
            'disagreements' => $run->disagreements($query->kind),
            'disagreement_count' => \count($run->disagreements()),
        ]);
    }

    #[Route('/evaluation/{runId}/examples/{answerId}', name: 'app_evaluation_example', requirements: ['runId' => '[\w-]+'], methods: ['GET'])]
    public function example(string $runId, string $answerId): Response
    {
        $run = $this->find($runId);
        $row = $run->row($answerId) ?? throw $this->createNotFoundException(\sprintf('Run "%s" has no example "%s".', $runId, $answerId));

        return $this->render('evaluation/example.html.twig', [
            'run' => $run,
            'row' => $row,
            'disagreement' => Disagreement::of($row),
            'outcome' => ReportedOutcome::fromRow($row),
        ]);
    }

    private function find(string $runId): SavedRun
    {
        return $this->runs->find($runId) ?? throw $this->createNotFoundException(\sprintf('No saved evaluation run "%s".', $runId));
    }
}
