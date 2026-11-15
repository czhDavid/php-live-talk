# 10: Web UI: evaluation page

**What to build:** A demo presenter shows the measurement live. A page lists the saved evaluation runs. For a chosen run it shows the headline metrics, the confusion matrix, per-rule metrics and a browsable list of disagreements. Each disagreement opens the same trace timeline used on the moderate page.

**Blocked by:** 06 (Web UI: moderate page), 08 (Evaluation core)

**Status:** ready-for-agent

- [ ] The page lists saved run reports, newest first, with their configuration snapshot.
- [ ] A run's detail view shows headline metrics, the confusion matrix and per-rule metrics. When ticket 09 has landed, it also shows cost and latency.
- [ ] The disagreement list shows the review text, the human verdict and the pipeline verdict. Each links to the trace view.
- [ ] The page states that evaluation fills a Symfony AI gap.
- [ ] A `WebTestCase` smoke test renders a fixture report.
