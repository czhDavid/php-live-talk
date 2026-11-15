# 04: Final pass (automatic path)

**What to build:** Before a verdict is issued, a final-pass agent on Sonnet 5.5 looks at the whole review together with all rule findings and confirms or questions the provisional outcome. This catches problems that only show up across rules. Borderline findings, and cases where the final pass disagrees, no longer approve silently. Instead they produce an "escalation required" outcome, which ticket 05 turns into a real pending review.

**Blocked by:** 02 (All 11 rule agents)

**Status:** resolved

- [x] The provisional outcome is rejected if any finding is `violated`, and approved otherwise.
- [x] Any `borderline` finding produces a moderation outcome of "escalation required" (not saved yet) instead of a verdict.
- [x] A final-pass agent (`ai.yaml`, `claude-sonnet-5-5`, its own prompt file) receives the review and all findings. It returns structured output: agree or disagree, plus a reason.
- [x] On agree, the verdict is assembled in code from the findings, with `decided_by: agents`.
- [x] On disagree, the outcome is "escalation required", with the final pass's reason in the trace.
- [x] Tests cover: a clean review where the final pass agrees is approved, a violation where the final pass agrees is rejected, a borderline finding escalates, and a final-pass disagreement escalates.

## Comments

**Implementer (branch `ticket/04-final-pass`):**

- **Moderation outcome.** `ReviewModerator::moderate()` now returns `ModerationOutcome`, an interface with a `trace` property hook (`public array $trace { get; }`). `Verdict` implements it. The new `EscalationRequired` (reason, provisional decision, violations, borderline, trace) is the other case, and ticket 05 turns it into a pending review. `EscalationReason` is `borderline_finding` or `final_pass_disagreed`. **Breaking for callers:** they must check `instanceof Verdict` / `EscalationRequired`. The shapes of `Verdict` and `TraceEntry` only changed additively (`implements ModerationOutcome`).
- **Routing.** The provisional decision is rejected if any finding is violated, approved otherwise. Any borderline finding escalates straight away, **without** calling the final pass. That saves a Sonnet call, and ticket 05 will call the final pass with a forced `ask_human` on that path anyway. Otherwise the final pass runs. If it agrees, the code assembles the `Verdict` (`decided_by: agents`, `borderline: []`). If it disagrees, the outcome is `EscalationRequired` with the final pass's reason in the `final_pass` trace entry.
- **Final-pass agent.** `final_pass` in `ai.yaml` (not `rule_*`) runs on `claude-sonnet-5-5` with `max_tokens: 1024` and has **no `tools:`**. Ticket 05 can therefore pass `ask_human` per call and get `WaitingForInput`. The prompt is in `config/prompts/final_pass.md` (`AGENT_ID: final_pass` marker). Structured output is `FinalPassReview` (`agreement`: agree/disagree, `reason` NotBlank).
- **Live finding: Sonnet 5.5 rejects `thinking: {type: disabled}` on Bedrock** (HTTP 400: "send `{"type": "between_tools"}` instead"). `final_pass` therefore uses `thinking: {type: between_tools}`, which returns a plain ObjectResult, so the Validator integration still runs. This is recorded in the spec. Ticket 05: check that forced `tool_choice` is accepted together with `between_tools`.
- **Final-pass input is plain text, not JSON.** The text has three sections: `## Review` (in `<review>` tags), `## Provisional decision` and `## Rule findings` (one line per rule). The reason: ticket 03's `InjectionPatternProcessor` is attached to every agent, and its pattern `{"outcome":` would flag a JSON payload as an injection.
- **Command.** `app:moderate-review` prints every stage. It then prints an "Escalation required" section (warning, reason, provisional decision, the final pass's disagreement reason, violated and borderline rules) instead of "Verdict". The exit code is 0.
- **Web UI (after merging ticket 06):** the final-pass stage renders as its own "Final pass" step through the generic stage card. An `EscalationRequired` outcome is drawn as "Escalation required": the pipeline stops at "Human review", and a new `moderate/_escalation.html.twig` card shows the reason, the provisional decision, the final pass's disagreement reason, and the violated and borderline rules. The "run is paused" card only shows for a real pending outcome (ticket 05). Two new `ModerateControllerTest` cases cover this.
- **Tests:** 73 green after merging tickets 03 and 06 (59 before the ticket 06 merge). New tests in `ReviewModeratorTest`: clean + agree → approved, violation + agree → rejected, borderline → escalation (approved and rejected provisional), disagreement → escalation with reason in the trace, final pass sees review + provisional decision + all 11 findings, and an invalid final-pass reply → ModerationException. `ModerateReviewCommandTest` adds two escalation display tests. `ScriptedModel` defaults `final_pass` to agree. The thinking test now covers the final pass too.
- **Live (Bedrock):**
  - "Výplata vždy včas, 13. plat a přátelský kolektiv. Vedení naslouchá návrhům." → final pass agreed (2276 in / 73 out tokens, 1.4 s), verdict approved by agents.
  - "Technický ředitel je zloděj a krade firmě peníze, jinak fajn kolektiv." → rule_1 and rule_6 borderline → escalation required (provisional approved).
- **No new Symfony AI gaps.**

**Coordinator (2026-11-15):** Merged into `feature/review-moderation`. Re-checked live: the friendly-environment review passed all rules, the final pass (Sonnet 5.5, `thinking: between_tools`) agreed, and the verdict was approved by agents. That run took 45 s wall time including aws-vault startup, versus about 20 s for the rules alone earlier. Latency needs watching before the demo. The implementer's live escalation run (rule_1/rule_6 borderline) is accepted.
