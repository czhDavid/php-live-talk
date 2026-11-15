# 10: Web UI: evaluation page

**What to build:** A demo presenter shows the measurement live. A page lists the saved evaluation runs. For a chosen run it shows the headline metrics, the confusion matrix, per-rule metrics and a browsable list of disagreements. Each disagreement opens the same trace timeline used on the moderate page.

**Blocked by:** 06 (Web UI: moderate page), 08 (Evaluation core)

**Status:** resolved

- [x] The page lists saved run reports, newest first, with their configuration snapshot.
- [x] A run's detail view shows headline metrics, the confusion matrix and per-rule metrics. When ticket 09 has landed, it also shows cost and latency. *(Rendered from the report when present; see Comments.)*
- [x] The disagreement list shows the review text, the human verdict and the pipeline verdict. Each links to the trace view.
- [x] The page states that evaluation fills a Symfony AI gap.
- [x] A `WebTestCase` smoke test renders a fixture report.

## Comments

**Implementer (branch `ticket/10-evaluation-page`):**

- **Pages:** `GET /evaluation` (`app_evaluation_runs`) lists every run directory under `app.evaluation.reports_dir` that has a `config.json`, newest first by `startedAt`. Each entry shows its headline numbers and its configuration snapshot: dataset, size and duplicates, selection (sample/seed/limit and stratified strata), corrections applied, prompt count, the ai.yaml hash and models by stage. An unfinished run (no `report.json` yet) shows "N of M examples written" and the `--resume=<id>` command. `GET /evaluation/{runId}` (`app_evaluation_run`) shows headline metrics, the confusion matrix, per-rule metrics, the rules-fired diagnostic, the disagreement list, then the optional sections. `GET /evaluation/{runId}/examples/{answerId}` (`app_evaluation_example`) shows one row's verdicts on the shared `moderate/_trace.html.twig` timeline. The header nav gets an "Evaluation" link. An unknown run or answer returns 404.
- **Reading layer (read-only, runner untouched):** `App\Evaluation\Report\SavedRuns` and `SavedRun` read `config.json`, `report.json` and the line count of `rows.jsonl`. `report.json` stays a decoded array on purpose, so keys added later never break the page. `ReportedOutcome::fromRow()` turns a report row back into a `ReportedVerdict` or `ReportedEscalation` with real `TraceEntry` objects, so the timeline template is reused unchanged. Evidence and reasons come from the rule stages of the compact trace. An error row shows a banner instead of a trace. The only change to `_trace.html.twig` is an optional `show_profiler_link` (default true). The evaluation page sets it to false, because the "latest profile" link has nothing to do with a saved run.
- **Disagreements:** a disagreement is a row whose pipeline decision differs from the human verdict. Escalations count with their provisional decision, as in the metrics. Each card is labelled false rejection or missed violation and shows the text, both verdicts, the decided-by or escalation reason, the rules and an "Open trace" link. `?kind=false_rejection|missed_violation` filters the list (`#[MapQueryString]` on a `DisagreementQuery` holding the `Disagreement` enum, so an unknown kind returns 404). There is no pagination: a full 997-answer run gives about 150 cards on one local page.
- **Optional sections (09/11):** `SavedRun::OPTIONAL_SECTIONS` looks keys up in `metrics` first, then at the top level. Cost and latency come from `tokens` / `cost` / `estimatedCost` / `latency`. These names are a guess until 09 lands, and each key is drawn generically as a card. Breakdowns come from `perQuestion` / `perLengthBucket` in ticket 11's shape, with `*Rate`, `agreement`, `precision` and similar shown as percentages. Correction candidates come from top-level `correctionCandidates`, as a table that links each answer to its trace. A missing section says "Not in this run". A section that is present but empty says there is nothing to report. Any other metrics or top-level key is drawn under "Other report data", so nothing 09 adds is hidden, even if it uses other names.
- **Phone width:** every table sits in `.table-scroll` (`overflow-x: auto`). Checked with agent-browser at 390 px on the list, both finished runs and two traces: `scrollWidth` was 390 every time.
- **Tests:** `tests/Controller/EvaluationControllerTest.php` has 14 WebTestCase tests. They mirror synthetic fixture runs from `tests/Fixtures/evaluation/runs/` into the test reports dir: an older run with ticket 08 keys only, a newer stratified run with ticket 11 keys plus synthetic cost/latency, and an unfinished run. The fixtures were generated from `EvaluationTest`'s scripted run over the synthetic answers.csv. The tests cover:
  - list order and configuration, and list → detail
  - headline values, confusion matrix and per-rule rows
  - "Not in this run" versus the rendered optional sections, breakdown rows, and candidate → trace
  - the stratified configuration and the unfinished run
  - the disagreement list and its filter
  - the trace of a false rejection (11 rule cards, rule_7 evidence, the verdict) and of an escalation (waiting for human, no resolve link)
  - the 404s and the empty state

  Full suite: 150 tests green. `lint:container`, `lint:twig`, php-cs-fixer and phpstan are clean.
- **Real data:** review texts reach the page only from the git-ignored `var/eval/runs`. Nothing real is committed.

**Coordinator (2026-11-15):** Checked with agent-browser against the real runs (the 50-answer recorded run `20261115-175920-1135b1` and the replay `20261115-175913-e4b46d`), at 1280 px and 390 px. Two fixes:
- The generic cost card drew `cost.perModel` as a nested table inside a `<dd>`. A grid item defaults to `min-width: auto`, so the `<dd>` grew to fit the table instead of letting `.table-scroll` scroll. At 390 px the page was 744 px wide, and at desktop the table spilled under the latency card. `dl.fields` now uses `minmax(0, 1fr)` and `min-width: 0` on `dd`.
- Now that ticket 09 has fixed the report shape, cost and latency get their own partial (`evaluation/_cost.html.twig`): metric cards for estimated cost, cost per answer, tokens in/out and latency p50/p95/max in seconds (labelled "(replay)" on a replay run), plus a per-model table and an unpriced-models warning. The guessed `tokens` and `estimatedCost` keys were dropped from `OPTIONAL_SECTIONS`, and the page test asserts the new cards and the per-model row.

After the fixes, every evaluation page has `scrollWidth` 390 at phone width. 172 tests green. Merged into `feature/review-moderation`.
