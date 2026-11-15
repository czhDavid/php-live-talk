# 08: Evaluation core

**What to build:** A policy author runs one console command over a human-reviewed dataset and learns how well the pipeline matches human moderators: overall agreement, precision and recall for rejection, a confusion matrix, escalation rate, accuracy on automatic decisions only, per-rule metrics and guardrail false positives. Each run is saved as a report and can resume after an interruption. Symfony AI has no evaluation feature, so this is minimal application code that fills a gap.

**Blocked by:** 05 (Human review: pause and resume)

**Status:** ready-for-agent

- [ ] A dataset loader reads JSONL and CSV: id, review text, human verdict, and optionally the rules applied and a note. A malformed row fails the load with its row number.
- [ ] The dataset and reports directories are git-ignored.
- [ ] The runner sends each example through `ReviewModerator::moderate`. It classifies the outcome as an automatic approve or reject (guardrail or agents) or as escalated.
- [ ] Evaluation uses an in-memory message store and pending index, so no real pending reviews are created.
- [ ] Metrics are computed against the human labels only: agreement, precision/recall/F1 for rejection, confusion matrix, escalation rate, accuracy on automatic decisions only, per-rule precision/recall (when labels exist), and guardrail rejections of reviews the human approved.
- [ ] A JSON report is written row by row with a configuration snapshot (models, prompt-file hashes, dataset hash, sample, seed). An interrupted run resumes from its last completed example.
- [ ] The console command takes a dataset path, `--limit`, a sample size with a seed, and a resume run id. It prints a headline table.
- [ ] Code comments mark the evaluation as filling a Symfony AI gap.
- [ ] `KernelTestCase` tests through the evaluation service use a synthetic fixture dataset of about 10 Czech examples (never real data) and scripted model replies. They cover: metrics equal hand-calculated values, no real pending reviews are created, resume skips completed rows, and a malformed row fails with its row number.
