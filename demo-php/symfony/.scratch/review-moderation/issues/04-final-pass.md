# 04: Final pass (automatic path)

**What to build:** Before a verdict is issued, a final-pass agent on Sonnet 5.5 looks at the whole review together with all rule findings and confirms or questions the provisional outcome. This catches problems that only show up across rules. Borderline findings, and cases where the final pass disagrees, no longer approve silently. Instead they produce an "escalation required" outcome, which ticket 05 turns into a real pending review.

**Blocked by:** 02 (All 11 rule agents)

**Status:** ready-for-agent

- [ ] The provisional outcome is rejected if any finding is `violated`, and approved otherwise.
- [ ] Any `borderline` finding produces a moderation outcome of "escalation required" (not saved yet) instead of a verdict.
- [ ] A final-pass agent (`ai.yaml`, `claude-sonnet-5-5`, its own prompt file) receives the review and all findings. It returns structured output: agree or disagree, plus a reason.
- [ ] On agree, the verdict is assembled in code from the findings, with `decided_by: agents`.
- [ ] On disagree, the outcome is "escalation required", with the final pass's reason in the trace.
- [ ] Tests cover: a clean review where the final pass agrees is approved, a violation where the final pass agrees is rejected, a borderline finding escalates, and a final-pass disagreement escalates.
