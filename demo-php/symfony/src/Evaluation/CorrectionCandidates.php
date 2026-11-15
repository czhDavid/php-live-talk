<?php

declare(strict_types=1);

namespace App\Evaluation;

/**
 * Short answers where the pipeline disagrees with the human label: candidates for the user to
 * review as label corrections. Short answers are where the export's labels are known to be
 * unreliable. Nothing is corrected automatically; a confirmed candidate goes into
 * eval/label-corrections.csv by hand. Labels that already have a correction were reviewed
 * and are left out.
 */
final class CorrectionCandidates
{
    /**
     * @param list<EvaluationRow> $rows
     *
     * @return list<array{answerId: string, questionId: string, length: int, humanVerdict: string, pipelineDecision: string, outcome: string, violatedRules: list<string>, borderlineRules: list<string>, text: string}>
     */
    public static function fromRows(array $rows): array
    {
        $candidates = [];
        foreach ($rows as $row) {
            if (!$row->hasAgentDecision() || null === $row->pipelineDecision || $row->agrees() || $row->labelCorrected || !LengthBucket::isShort($row->text)) {
                continue;
            }
            $candidates[] = [
                'answerId' => $row->answerId,
                'questionId' => $row->questionId,
                'length' => LengthBucket::length($row->text),
                'humanVerdict' => $row->humanVerdict->value,
                'pipelineDecision' => $row->pipelineDecision->value,
                'outcome' => $row->outcome->value,
                'violatedRules' => $row->violatedRules,
                'borderlineRules' => $row->borderlineRules,
                'text' => $row->text,
            ];
        }

        return $candidates;
    }
}
