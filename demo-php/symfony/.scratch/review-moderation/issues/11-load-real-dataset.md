# 11: Load the real dataset

**What to build:** The evaluation runs on the team's real export of 1,000 human-moderated answers (`var/eval-data/atmoskop_public_text_answer.csv`): 817 approved and 183 discarded. The loader understands its headerless 6-column format, deduplicates it, and applies the reviewed label corrections. A first sampled live run is recorded, giving the policy author real numbers for both false rejections and missed violations. See the spec's "Evaluation → Dataset" and "Label corrections" sections.

**Blocked by:** 08 (Evaluation core)

**Status:** ready-for-agent

- [ ] The loader reads the headerless CSV with the column mapping in the spec, including answer texts that span several lines. The human verdict comes from col 4: `SHOW_ANSWER` means approved and `DISCARDED_NOT_APPROVED` means rejected. Any other status fails with the row number.
- [ ] Answer ids are deduplicated (one id appears 4 times in this export), and the dropped count is reported. A wrong column count fails with the row number.
- [ ] Label corrections: the committed corrections file `eval/label-corrections.csv` (answer id, corrected verdict, optional rules, reason, date, and no review text) is applied on load. The report lists how many corrections were applied and which ids they touched. The file starts with only the corrections the user has confirmed.
- [ ] Reports show the false-rejection rate and the missed-violation rate overall, per question (17 / 18) and per text length bucket, plus rejection precision/recall/F1.
- [ ] The export has no per-rule labels, so the report shows which rule agents fired on human-rejected answers as a diagnostic, not a score.
- [ ] Disagreements on short answers are listed as correction *candidates* for the user to review. Nothing is corrected automatically.
- [ ] A loader test uses a small synthetic fixture in the same 6-column format (never real rows), including a multi-line text, a duplicate id and an unknown status.
- [ ] A first live sampled run (stratified by human verdict, about 50 answers, fixed seed) goes through `aws-vault exec alma/career-atmoskop-dev -- …`, in record mode once ticket 09 has landed. Its headline metrics are shared with the user.
