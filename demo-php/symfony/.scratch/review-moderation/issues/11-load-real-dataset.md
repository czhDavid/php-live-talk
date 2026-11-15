# 11: Load the real dataset

**What to build:** The evaluation runs on the team's real export of 1,000 human-moderated answers (`var/eval-data/atmoskop_public_text_answer.csv`): 817 approved and 183 discarded. The loader understands its headerless 6-column format, deduplicates it, and applies the reviewed label corrections. A first sampled live run is recorded, giving the policy author real numbers for both false rejections and missed violations. See the spec's "Evaluation → Dataset" and "Label corrections" sections.

**Blocked by:** 08 (Evaluation core)

**Status:** resolved

- [x] The loader reads the headerless CSV with the column mapping in the spec, including answer texts that span several lines. The human verdict comes from col 4: `SHOW_ANSWER` means approved and `DISCARDED_NOT_APPROVED` means rejected. Any other status fails with the row number.
- [x] Answer ids are deduplicated (one id appears 4 times in this export), and the dropped count is reported. A wrong column count fails with the row number.
- [x] Label corrections: the committed corrections file `eval/label-corrections.csv` (answer id, corrected verdict, optional rules, reason, date, and no review text) is applied on load. The report lists how many corrections were applied and which ids they touched. The file starts with only the corrections the user has confirmed.
- [x] Reports show the false-rejection rate and the missed-violation rate overall, per question (17 / 18) and per text length bucket, plus rejection precision/recall/F1.
- [x] The export has no per-rule labels, so the report shows which rule agents fired on human-rejected answers as a diagnostic, not a score.
- [x] Disagreements on short answers are listed as correction *candidates* for the user to review. Nothing is corrected automatically.
- [x] A loader test uses a small synthetic fixture in the same 6-column format (never real rows), including a multi-line text, a duplicate id and an unknown status.
- [x] A first live sampled run (stratified by human verdict, about 50 answers, fixed seed) goes through `aws-vault exec alma/career-atmoskop-dev -- …`, in record mode once ticket 09 has landed. Its headline metrics are shared with the user. *(Done by the coordinator; see Comments.)*

## Comments

**Implementer (branch `ticket/11-real-dataset`):**

- **Already there from ticket 08:** the 6-column loader (multi-line quoted texts, status mapping, unknown status / wrong column count fail with the row number), dedupe with the dropped count, and the corrections file applied on load with the corrected ids in the report. The fixture `tests/Fixtures/evaluation/answers.csv` (synthetic) has the multi-line text and the duplicate id. The unknown status is an inline synthetic CSV in `DatasetLoaderTest`.
- **Loader edge cases added:** Windows line breaks inside texts become `\n` (19 texts in the real export contain `\r\n`, so the model now sees the same text whatever the export's line endings), a UTF-8 byte order mark is skipped (spreadsheet re-saves), and a last row without a final newline loads. Row and line numbers stay right after `\r\n`.
- **Per-question and per-length breakdowns:** `EvaluationMetrics::$perQuestion` and `::$perLengthBucket`, each group with `examples, humanApproved, humanRejected, falseRejections, missedViolations, agreement, falseRejectionRate, missedViolationRate` (escalations count with their provisional decision, as in the overall rates). Length buckets (`App\Evaluation\LengthBucket`, characters of the trimmed text): `0-30`, `31-150`, `151+`. 150 matches the spec's "over 150 characters" observation, and 30 is the short-answer cut-off.
- **Correction candidates:** `App\Evaluation\CorrectionCandidates`: short answers (up to 30 characters) where the pipeline's decision (provisional for escalations) differs from the human label, leaving out errors and answers that already have a correction (already reviewed). Each lists answer id, question, length, human verdict, pipeline decision, outcome, violated and borderline rules, and the text. They are in `report.json` and printed by `app:evaluate` with the note that nothing was corrected. Nothing is ever written to `eval/label-corrections.csv`; it is unchanged (only the confirmed 402940 correction).
- **Stratified sampling:** `--stratify` (needs `--sample`): the sample is drawn per human verdict in the dataset's proportions (largest remainder, so the sizes add up), seeded, dataset order kept, then `--limit`. On the real export, `--sample 50 --stratify` gives 41 approved and 9 rejected. Resume re-draws the same stratified sample.
- **Report additions (additive, no renames):** `metrics.perQuestion`, `metrics.perLengthBucket`, top-level `correctionCandidates` in `report.json` (also `EvaluationReport::$correctionCandidates`), and `config.selection.stratify` + `config.selection.strata` (only on stratified runs). The headline table has a new `Sample` column, and there are new "Per question", "Per text length" and "Label correction candidates" sections.
- **Real export check (loader only, no model calls):** 1,000 rows → 997 examples, 3 duplicates dropped, 1 correction applied (402940). After corrections: 815 approved / 182 rejected; q17 493 / 46, q18 322 / 136; length 0-30 206 / 10, 31-150 437 / 61, 151+ 172 / 111. No `\r` left in any text.
- **Fixture change:** in `answers.csv`, 1009 is now a short text ("Vedoucí skladu je hrozný.", still a missed violation) and 1010 a long one (over 150 characters, same trigger), so the buckets and the candidate listing have something to show. Ticket 08's expected numbers are unchanged.
- **Live sampled run: not done here.** Planned command once ticket 09's record mode is in: `aws-vault exec alma/career-atmoskop-dev -- bin/console app:evaluate --sample 50 --seed 1 --stratify` plus 09's record option.

**Coordinator (2026-11-15):** First live sampled run: `aws-vault exec alma/career-atmoskop-dev -- bin/console app:evaluate --sample 50 --seed 1 --stratify --record` → run `20261115-175920-1135b1`, 50 answers (41 approved / 9 rejected), 0 errors, $0.44 at list prices ($0.0089 per answer), p50 17.2 s / p95 19.5 s per answer.
- Agreement 90.0 %, rejection precision 83.3 %, recall 55.6 %, F1 66.7 %.
- False-rejection rate 2.4 % (1 of 41), missed-violation rate 44.4 % (4 of 9, counting escalations by their provisional decision).
- Escalation rate 32.0 % (16 of 50). Automatic accuracy 97.1 % of 34. No guardrail false positives.
- Confusion matrix: human approved → 31 approved / 0 rejected / 10 escalated; human rejected → 1 approved / 2 rejected / 6 escalated.
- 1 correction candidate: 403965, a 12-character answer naming a role (human rejected, pipeline escalated with rule_1/rule_9 borderline). Not applied.

Shared with the user.
