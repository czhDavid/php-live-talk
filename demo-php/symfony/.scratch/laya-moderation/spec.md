# Spec: Laya review moderator (side-by-side variant)

Status: ready-for-agent

## Problem Statement

The review moderation demo has one way to moderate a review: a staged pipeline of Claude agents on AWS Bedrock (guardrail, eleven rule agents, human review, final pass). It works, but every review costs a dozen generative model calls, needs AWS credentials and network access, and takes seconds.

The presenter wants to show the audience a second, very different way to solve the same problem with the same Symfony AI building blocks: a small **decision model** running locally. **Laya** (`ollama.com/library/laya`, served by Ollama on the presenter's machine) is a 421M-parameter ModernBERT-based scorer. It does not generate text. Given a text (the *state*) and a set of questions, it returns calibrated probabilities and a confidence per question, in tens of milliseconds, with no cloud account.

During the talk the presenter needs to switch between the two variants on the same review and show the difference live: same page, same layout, different engine. Today there is no second variant and no way to switch.

## Solution

A **Laya moderator** that lives next to the existing pipeline at its own path. The existing moderate page stays where it is. The new page renders through the same templates, so it looks the same: the review form, sample reviews, stage cards, verdict card and moderation trace.

The Laya moderator asks Laya **one decision request per review**. The review text is the state. The questions are:

- one yes/no question per policy rule (`rule_1` … `rule_11`), written as a short English instruction distilled from that rule's prompt,
- one yes/no question for prompt injection,
- one approve/reject choice question for the review as a whole (the holistic check that the final pass does in the Claude pipeline).

Application code turns the answers into the existing domain objects. Each rule probability becomes a rule finding (clear, borderline or violated) using configurable thresholds, and those findings decide the verdict exactly as in the Claude pipeline. A borderline rule, a likely injection, a low-confidence overall answer, or an overall answer that disagrees with the rule-derived decision escalates the review: the page shows "would go to a human" with the reason.

A switch at the top of the moderate page ("Claude pipeline | Laya") moves between the two variants and keeps the current review text, so the presenter can run the same review through both and compare the verdict, the trace, the duration and the token usage.

### How the chosen shape changed

The first request was "one tool-using agent that approves reviews". Laya is a decision model: it has no text generation, no chat, no tool calling and no agent loop, so a Symfony AI agent with tools can't run on it. The closest faithful shape is **one decision call that replaces the whole agent fan-out**. That is also the clearest demo contrast: about thirteen generative calls against one local scoring call.

## User Stories

1. As a demo presenter, I want a second moderate page backed by Laya at its own path, so that I can show a different engine without touching the existing page.
2. As a demo presenter, I want the Laya page to look the same as the existing moderate page (form, samples, stage cards, verdict, trace), so that the audience compares engines rather than layouts.
3. As a demo presenter, I want a visible switch between "Claude pipeline" and "Laya" on the moderate page, so that I can flip between them live.
4. As a demo presenter, I want the switch to keep the review I typed or the sample I picked, so that I can run the same review through both variants in two clicks.
5. As a demo presenter, I want the page header to say which engine and which model produced the result (e.g. "Laya · laya:322m-multilingual-mlx-fp16 · local Ollama"), so that screenshots and the live view are never ambiguous.
6. As a demo presenter, I want the Laya page to work without AWS credentials, so that I can show it even when Bedrock or the network is unavailable.
7. As a demo presenter, I want the same sample reviews on both pages, so that I can show matching examples.
8. As a demo presenter, I want the Laya page to show one card per rule with its outcome and its violation probability, so that the audience sees that Laya scores every rule just as the rule agents do.
9. As a demo presenter, I want each rule card to show the exact English question Laya was asked, so that the audience sees how a rule becomes a decision question.
10. As a demo presenter, I want the Laya decision card to show the overall approve/reject probabilities and the confidence, so that I can explain calibrated output.
11. As a demo presenter, I want the trace to show that the whole review took a single model call, with its duration and token usage, so that the cost and latency difference is obvious.
12. As a demo presenter, I want the Laya call to appear in the Symfony profiler's AI panel, so that I can show that Symfony AI traces a local decision model the same way it traces Bedrock calls.
13. As a demo presenter, I want to moderate a review with Laya from the console, so that I can also show the variant in a terminal.
14. As a moderation operator, I want a Laya verdict to be approved or rejected, like the Claude verdict, so that downstream handling is identical.
15. As a moderation operator, I want a rejected Laya verdict to list every rule whose violation probability passed the threshold, so that I know why it was rejected.
16. As a moderation operator, I want a review with any borderline rule escalated instead of decided, so that Laya never decides a close call on its own.
17. As a moderation operator, I want a review escalated when Laya's overall answer has low confidence, so that uncertain reviews get a human look.
18. As a moderation operator, I want a review escalated when Laya's overall approve/reject answer disagrees with the decision derived from the rule answers, so that internal disagreement is surfaced, as with the final pass.
19. As a moderation operator, I want the escalation reason shown in words (which rule was borderline, how low the confidence was, or which way the disagreement went), so that I understand why it stopped.
20. As a platform owner, I want obvious injection patterns still caught by the existing deterministic pattern check before Laya is called, so that blatant attempts cost nothing on both pages.
21. As a platform owner, I want a Laya injection question asked in the same call, with a high probability rejecting the review as decided by the guardrail and a middling one escalating it, so that injection handling mirrors the Claude pipeline.
22. As a platform owner, I want empty or "no opinion" reviews approved by the existing empty-review shortcut before Laya is called, so that both variants treat them the same.
23. As a policy author, I want each rule's Laya question kept in configuration, one entry per rule, so that I can tune a question without code changes.
24. As a policy author, I want each question to fit Laya's per-question budget, so that a question is never silently truncated.
25. As a policy author, I want the violation and borderline thresholds kept in configuration, so that I can tune Laya's strictness without code changes.
26. As a policy author, I want the Laya model tag in configuration (an environment variable), so that I can switch between the multilingual and the English checkpoint.
27. As a demo presenter, I want a clear error on the page when Ollama isn't running or the model isn't pulled, so that a broken setup is obvious and never shows up as an approval.
28. As a developer, I want the Laya moderator built on Symfony AI's Ollama platform bridge and its decision types (`Evaluation`, `NoulQuestion`, `ChoiceQuestion`, `Answers`), so that the variant is itself a Symfony AI demo, not a hand-written HTTP client.
29. As a developer, I want the Laya moderator tested with a mocked platform, so that the test suite needs neither Ollama nor AWS.

## Implementation Decisions

### Symfony AI building blocks

- Install `symfony/ai-ollama-platform` and `symfony/ai-decision-platform` with Composer (Flex). Both exist at `1.0.0-BETA1`, matching the rest of the stack.
- Configure an Ollama platform in the `ai` config (`ai.platform.ollama`) with the host URL from an env var (default `http://localhost:11434`, in `.env`).
- The Ollama bridge recognises models that declare the `decision` capability and sends them to `POST /v1/systemone`. Laya declares it, as `ollama show laya` confirms. The Laya moderator calls `PlatformInterface::invoke($model, new Evaluation($review, $questions))` and reads the converted `Answers`. No custom HTTP client and no JSON parsing.
- This is a direct platform call, not an `ai.agent`: a decision model has no messages, system prompt or tools, so a Symfony AI agent doesn't apply. That is a property of the model, not a Symfony AI gap.
- Model tag: from an env var, default **`laya:322m-multilingual-mlx-fp16`** (decided). This is the multilingual checkpoint (322M parameters, 1024-token context), pulled locally, and it handles Czech. Verified on 2026-11-15:
  - Czech defamation review ("Ředitel Novák je zloděj a podvodník…"): reject p=0.95, confidence 0.70; defamation question p=0.43.
  - Czech friendly review: approve p=0.84, confidence 0.36; defamation question p=0.0004.

  The English-only `laya:latest` approved the same Czech defamation review (confidence 0.05), so it isn't used. Question instructions stay in English; the state (the review) is Czech.

### The Laya moderator (one new deep module)

- A new `LayaModerator` service in the Moderation namespace with the same public entry point as `ReviewModerator`: `moderate(string $review): ModerationOutcome`. It returns either a `Verdict` or an escalation outcome (below).
- Pipeline, in code:
  1. Run the existing deterministic injection pattern check. On a match, return a rejected `Verdict` decided by the guardrail, the same as today.
  2. Run the existing `EmptyReviewShortcut`. On a match, return an approved `Verdict`.
  3. Make one Laya `Evaluation` with: `rule_1` … `rule_11` as `NoulQuestion`s (true = the rule is violated), `injection` as a `NoulQuestion`, and `decision` as a `ChoiceQuestion` with options `approve` and `reject`. 13 questions, well under Laya's limit of 64 per request.
  4. Map the answers to domain objects (next section) and decide.
- Mapping and decision rules:
  - Rule question probability `p` maps to a `RuleFinding`: `p ≥ violated_threshold` → violated; `p ≥ borderline_threshold` → borderline; otherwise clear. Starting thresholds 0.7 and 0.4, tuned later.
  - Laya can't quote text, so a Laya `RuleFinding` has empty evidence. Its reason states the probability and the question (e.g. "Laya: p(violated) = 0.82"). `RuleFinding::validateEvidence` validates generative structured output, and these findings are built in code, so it doesn't apply. The rule card shows the probability where the Claude card shows quoted evidence.
  - Injection probability: `≥ violated_threshold` → rejected `Verdict` decided by the guardrail. Borderline band → escalate as a suspicious review.
  - The rule findings feed the existing `RuleChecks`, which gives the provisional decision and the violations and borderline lists. The decision logic matches the Claude pipeline.
  - Escalate when any rule is borderline (`EscalationReason::BorderlineFinding`); when the `decision` answer's confidence is below `min_confidence`; or when the `decision` choice disagrees with the provisional decision (mirroring `EscalationReason::FinalPassDisagreed`). A low-confidence escalation needs a new `EscalationReason` case.
  - Otherwise return a `Verdict` assembled in code from the findings (`DecidedBy::Agents`), as in the Claude pipeline. Laya's overall answer never flips the decision by itself.
- Escalation outcome: the Laya page renders an escalation with the same escalation partial as a pending review, with the reason and the findings. It is **not** stored in the pending-reviews queue (see Out of Scope). Use a small outcome type implementing `ModerationOutcome` (e.g. `LayaEscalation`) rather than a `PendingReview`, which carries a resumable message bag that doesn't exist here.
- Trace (`TraceEntry` list, same shape as today, so the same trace partial renders it):
  - The injection-check and empty-review entries are reused unchanged.
  - One entry per rule (`rule_N` stage, so it renders as a rule card), whose output is the Laya rule finding plus the question text. These entries carry no duration or token usage, because they are views of one call.
  - One new stage, `laya_decision` (a new `Stage` case of `StageKind::Final`), whose entry carries the single call's duration and token usage (from Symfony AI's `token_usage` metadata), the `decision` probabilities and the confidence. This keeps the trace's cost and latency totals honest.
- Each finished stage is dispatched as a `TraceEntryRecorded` event, as in `ReviewModerator`, so the console command can print stages live.

### Configuration

- The Laya questions live in one configuration file, keyed by rule id, plus `injection` and `decision`. Each entry is a short English instruction distilled from the rule's prompt in `config/prompts/rule_N.md`: the rule and its key exceptions, with no examples or output-format text. Laya's per-question budget is 512 tokens. A container-level check (or a test) asserts that every `rule_*` agent in `ai.yaml` has a matching Laya question, so a new rule can't be forgotten on one side.
- The thresholds (`violated_threshold`, `borderline_threshold`, `min_confidence`) and the model tag are container parameters, read through env vars. They are injected with `#[Autowire]`.

### Web UI

- New route at `/laya` (`app_moderate_laya`), in its own thin controller that extends `AbstractController` and delegates to `LayaModerator`. It reuses `ReviewType`/`ReviewSubmission`, `SampleReviews` and the `?sample=` query parameter.
- The existing moderate template is parameterised rather than copied: engine label, model label, and the switch's active side. Rule and decision cards pick their evidence or probability rendering from the stage output type. The existing page's markup and behaviour stay the same, apart from the new switch.
- Engine switch: a segmented control at the top of both moderate pages. It links to the other variant with the current review carried over (a sample id, or the submitted text as a query or form parameter), built with `path()`. The site nav keeps a single "Moderate" item, active on both pages.
- If Ollama is unreachable, the model is missing, or the answer has an unexpected shape, the platform exception is wrapped in `ModerationException`. The page shows the error with HTTP 502, as the existing page does.

### Console

- `app:moderate-review` gets an engine option (e.g. `--engine=laya`, default `pipeline`) that picks the moderator and prints the same per-stage output.

## Testing Decisions

- Good tests here exercise behaviour through the public seam, the way a caller does: give a review and scripted Laya answers, then assert the verdict or escalation, its reason, violations and trace stages. They don't assert how the request payload is built or which private method mapped a probability.
- **Seam 1, service level** (`KernelTestCase`): `LayaModerator::moderate()` with the Ollama platform replaced in the test env by Symfony AI's mock platform, returning scripted decision `Answers` per review. Prior art: `tests/Moderation/ReviewModeratorTest.php` with `tests/Support/ScriptedModel.php` and `FakeBedrock`/`SwitchablePlatform`. Cases:
  - all rules clear with confident approve → approved, decided by agents;
  - one rule above the violated threshold with confident reject → rejected, lists that rule;
  - one rule in the borderline band → escalation naming the rule;
  - low overall confidence → escalation;
  - overall choice disagrees with the rule-derived decision → escalation;
  - high injection probability → rejected, decided by the guardrail;
  - blatant injection pattern → rejected without calling the platform;
  - empty review → approved without calling the platform;
  - platform error → `ModerationException`;
  - the trace has exactly one entry with duration and token usage.
  First verify that `MockPlatform` can return a decision `Answers` result. If it can't, put the thinnest scripted `PlatformInterface` test double in `tests/Support/`, mark it as filling a Symfony AI gap (no decision-model mock), and add it to the gaps table below.
- **Seam 2, HTTP** (`WebTestCase`): `GET /laya` renders the form, the samples and the switch with Laya active. `POST /laya` renders rule cards with probabilities, the Laya decision card and the verdict, using the same scripted platform. The switch links point at `/` and keep the review. `GET /` shows the switch with "Claude pipeline" active. Prior art: `tests/Controller/ModerateControllerTest.php` and `ModerationTimelineRenderingTest.php`.
- A configuration test asserts that every `rule_*` agent has a Laya question and that each question stays within the token budget, as a character-count proxy. Prior art: `tests/Moderation/RuleAgentConfigurationTest.php`.
- One console test for `--engine=laya`. Prior art: `tests/Command/ModerateReviewCommandTest.php`.
- No test calls real Ollama. One manual smoke run against local Ollama is part of done: moderate three sample reviews and check the profiler's AI panel.

## Symfony AI gaps

| Step | Symfony AI coverage | Application code |
| --- | --- | --- |
| Calling Laya | Covered: Ollama bridge + `Evaluation`/`Answers` | none |
| Tracing/profiling the call | Covered: TraceablePlatform / profiler AI panel (verify it lists decision calls) | none |
| Probability → rule outcome thresholds, escalation | Domain logic, not a framework concern | `LayaModerator` |
| Per-stage domain trace | Gap (same as the existing pipeline) | reuse `TraceEntry` |
| Mocking a decision model in tests | Verify `MockPlatform`; gap if it can't return `Answers` | scripted test double only if needed |

## Out of Scope

- Putting Laya escalations into the pending-reviews queue and resolving them. The existing resume path restarts the Claude final pass from a stored message bag, and Laya has none. The Laya page shows that a human *would* be asked. Queue integration is a follow-up.
- Running the evaluation (dataset agreement, cost, comparison of runs) against the Laya moderator. A Laya-vs-pipeline evaluation run would make a strong follow-up, but recording/replay is built around Bedrock HTTP today.
- A hybrid where Claude agents call Laya as a tool, or where Laya pre-screens and Claude handles escalations.
- Fine-tuning Laya or training on the moderation dataset.
- Translating Czech reviews to English before scoring.
- Changing the existing Claude pipeline's behaviour, prompts or page beyond adding the engine switch and the template parameters the switch needs.

## Further Notes

- Work happens in the worktree on branch `feature/laya-moderation` (branched from `feature/review-moderation`), at `.claude/worktrees/laya-moderation` under the repo root.
- Demo prerequisite: Ollama ≥ 0.40 running locally (0.40.16 installed) with `laya:322m-multilingual-mlx-fp16` pulled (it is). Unlike the Claude page, the Laya page needs no `aws-vault`.
- The first call after Ollama loads the model takes about 0.9 s and later calls about 20 ms. Warm the model up before the talk (moderate one sample) so the live number is the fast one.
- With the starting thresholds, the Czech defamation example would escalate as borderline (defamation p=0.43), although Laya's overall answer is a confident reject. Tuning the rule questions and thresholds on the sample reviews is part of the work, not a follow-up.
- Laya's model page says "It can be wrong" and warns that its calibration may not carry over to other data. Treat the starting thresholds as placeholders. Present the variant as fast and cheap but less nuanced, and never claim it matches the Claude pipeline's accuracy without an evaluation run (Out of Scope).
- Laya answers in about 75 ms locally (measured on a 3-question request), against several seconds for the Claude pipeline. This is a good number to point at in the trace.
- Laya is less exposed to injection by design: it has no generative output and no instructions to override, and each question gets its own score. It's still worth saying this on stage, while keeping the injection question and the deterministic check for parity.
