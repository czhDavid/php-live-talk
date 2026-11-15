# Spec: Laya rule checks (side-by-side variant)

Status: ready-for-agent

## Problem Statement

The review moderation demo checks the eleven policy rules with eleven Claude agents on AWS Bedrock. That is about a dozen generative calls per review, each needing AWS credentials and network access. The presenter wants to show the audience a cheaper way to do the rule checks with the same Symfony AI building blocks: **Laya** (`ollama.com/library/laya`), a small local *decision model* served by Ollama. Laya doesn't generate text. It scores a question about a text and returns a calibrated probability.

During the talk the presenter needs to run the same review through both variants and compare them live: same page, same pipeline, different rule checker.

## Solution

The rule-check stage sits behind an abstraction, `RuleChecker`, with two implementations:

- **Claude rule agents** (`AgentRuleChecker`): the existing behaviour, one `rule_*` agent per rule returning a structured `RuleFinding`.
- **Laya** (`LayaRuleChecker`): one yes/no question per rule, sent to Laya through Symfony AI's Ollama bridge. Laya's violation probability becomes a rule finding: clear, borderline or violated, decided by configurable thresholds.

Everything else is unchanged and shared by both variants: the pattern check and guardrail agent (Claude), the empty-review shortcut, the `review_moderation` workflow, human review with pending reviews, the **Claude final pass**, and the verdict.

- `/` is the original page (rules checked by Claude agents).
- `/laya` is the same page with Laya checking the rules.
- A switch on the page ("Rules: Claude agents | Rules: Laya") moves between them and keeps the review text.
- `app:moderate-review --engine=laya` does the same in the console.
- Pending reviews from both variants share one queue and resolve the same way: the final pass is Claude in both.

## User Stories

1. As a demo presenter, I want the same moderate page at `/laya` with Laya checking the rules, so that I can show a different rule engine without touching the original page.
2. As a demo presenter, I want a switch between the two variants that keeps the current review, so that I can run the same review through both in two clicks.
3. As a demo presenter, I want the guardrail, human review and final pass to be identical in both variants, so that the comparison isolates the rule checks.
4. As a demo presenter, I want each Laya rule card to show the question Laya was asked, the violation probability and the model, so that the audience sees how a rule becomes a decision question.
5. As a demo presenter, I want the rule step labelled as "Laya questions" with Symfony AI's Ollama decision model building block, so that the trace says which engine ran.
6. As a demo presenter, I want each Laya call in the trace with its duration and token usage and in the Symfony profiler's AI panel, so that cost and latency are visible.
7. As a demo presenter, I want `app:moderate-review --engine=laya`, so that I can show the variant in a terminal.
8. As a moderation operator, I want a borderline Laya probability to pause the review for a human, as a borderline agent finding does, so that Laya never decides a close call alone.
9. As a moderation operator, I want the Claude final pass to still review every automatic Laya outcome and escalate when it disagrees, so that Laya's misses have a safety net.
10. As a moderation operator, I want Laya escalations in the same pending-reviews queue, resolved the same way, so that there is one human workflow.
11. As a moderation operator, I want an Ollama failure to fail the moderation with a clear error and never approve, so that a broken setup is obvious.
12. As a policy author, I want Laya's questions and thresholds in configuration, so that I can tune them without code changes.
13. As a policy author, I want a test that fails when a rule agent has no Laya question or the other way round, so that the two variants always judge the same policy.

## Implementation Decisions

- **Seam.** `RuleChecker::check(string $review): iterable<CheckedRule>` yields one `CheckedRule` (a `RuleFinding` plus its `TraceEntry`) per rule, in rule order, as each check finishes. Yielding lets `ReviewModerator` announce each stage live as before. `ReviewModerator` takes a `RuleChecker` (aliased to `AgentRuleChecker`) instead of the agent locator and gains `withRuleChecker()`.
- **Selection.** `RuleEngine` enum (`agents`, `laya`). Rule checkers are tagged with their engine value (`#[AutoconfigureTag]` on the interface, `#[AsTaggedItem]` on each implementation). `ReviewModerators::for(RuleEngine)` returns the moderator with that checker. No YAML service definitions.
- **Laya via Symfony AI.** `symfony/ai-ollama-platform` + `symfony/ai-decision-platform` (1.0.0-BETA1), installed with Composer and configured as `ai.platform.ollama` with `OLLAMA_ENDPOINT`. The bridge detects the `decision` capability and calls `/v1/systemone`. The checker calls `PlatformInterface::invoke($model, new Evaluation($review, ['violated' => new NoulQuestion(...)]))` and reads `Answers`. No custom HTTP or JSON code. A decision model has no messages or tools, so it is a platform call, not an `ai.agent`; that is a property of the model, not a Symfony AI gap.
- **Model.** `LAYA_MODEL=laya:322m-multilingual-mlx-fp16` (multilingual, handles Czech). The English-only `laya:latest` approved a Czech defamation review.
- **One request per rule.** Each rule gets its own trace entry, duration and token usage, like the agents. That costs about 25 ms per rule locally, about 250 ms per review.
- **Mapping.** `p ≥ 0.7` → violated, `p ≥ 0.4` → borderline, otherwise clear (`app.laya.*_threshold`). Laya can't quote text, so findings carry empty evidence and the reason states the probability. The trace output is a `LayaRuleScore` (rule, outcome, probability, reason, question, model), rendered by the generic stage card. The verdict, escalation, pending and console views skip the quote when evidence is empty.
- **Questions** (`config/laya.yaml`, imported by `services.yaml`): one short, literal question per rule, in Czech or English, whichever scored better. They were tuned on the sample reviews (see Further Notes).
- **UI.** One controller action, two `#[Route]`s (`/` and `/laya`) with an `engine` route default resolved to the enum. The template takes `engine` and `engine_routes`; the form and samples post to the current engine's route; the switch carries the text as `?text=`. The trace partial labels the rule step from its outputs (the `rule_engine` Twig filter), so saved traces on the pending page label correctly too.

## Testing Decisions

- Tests exercise the public seams with Symfony AI's mock platform. `ai.platform.ollama` is replaced in the test env, like Bedrock, by `MockPlatformFactory` with a `ScriptedLaya` closure that answers per rule (recognised by its question) with a scripted probability. The mock platform returns `ObjectResult(Answers)` without trouble, so there is no testing gap.
- `LayaModerationTest` (service): clean → approved with no Claude rule agent called; violation; borderline → pending in the shared queue; the final pass can still disagree; per-rule trace with question, probability and token usage; guardrail block before Laya; Ollama failure → `ModerationException`.
- `LayaModerateControllerTest` (HTTP): `/laya` renders Laya cards, the verdict and the final pass; `/` still uses agents; the switch keeps the review; samples stay on `/laya`; an Ollama failure gives a 502 with the error.
- `RuleCheckerConfigurationTest`: same rule ids in both checkers; questions within Laya's budget.
- Console test for `--engine=laya`; rendering test for Laya cards.
- The existing suite is unchanged and passes (188 tests).

## Out of Scope

- An evaluation run with Laya (`app:evaluate --engine=laya`). It would give the honest accuracy comparison; the evaluation still uses the default moderator.
- Laya for the guardrail or the final pass.
- Per-rule thresholds, and question tuning on the real dataset rather than the samples.

## Further Notes

- Measured on the samples with the final questions and thresholds:
  - Caught: copied opinion (rule 10, 0.84), a salary figure (rule 7, 0.75), a phone number (rule 3, 0.74), financial trouble (rule 11, 0.98), and the name + salary sample (rule 1 violated, others borderline → human).
  - Missed: the factual unpaid-hours claim (rule 6, 0.09), interview-only reviews (rule 9) and a lone full name. A clean "thrown in at the deep end" review escalates (rules 6 and 7 borderline).
  - Long policy wording and true/false criteria made Laya fire on almost everything.
  - Present Laya as fast, local and free but less nuanced, with the Claude final pass and human review behind it.
- Warm the model before the talk: the first call loads it (about 0.9 s).
- The guardrail and final pass are still Claude on Bedrock, so `/laya` needs `aws-vault` like `/`.
