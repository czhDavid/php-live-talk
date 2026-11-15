# 01: Single-rule tracer bullet

**What to build:** A moderation operator can moderate a review from the console and get a verdict, produced by one Symfony AI rule agent (rule 7, salary figures) running on Bedrock Haiku 5.5. This proves the whole stack end to end: `ReviewModerator`, agent config in `ai.yaml` with a prompt file, structured output into a readonly rule-finding DTO, verdict assembly in code, a moderation trace, a console command, and a test that uses Symfony AI's mocks. Every later ticket widens this path. See the spec at `.scratch/review-moderation/spec.md`.

**Blocked by:** None (can start immediately)

**Status:** resolved

- [x] `symfony/test-pack` is installed through Flex, and `php bin/phpunit` runs.
- [x] A rule-7 agent is declared in `ai.yaml` on `bedrock.default` / `claude-haiku-5-5`. Its system prompt is loaded from a prompt file containing the shared preamble, the rule text and rule 7's examples from the original policy.
- [x] The agent returns a rule finding as Symfony AI structured output, validated by Validator: rule id, outcome `clear` / `borderline` / `violated`, verbatim evidence, and reason.
- [x] `ReviewModerator::moderate(review)` returns a verdict with `decision` (approved / rejected), `violations`, `borderline`, `decided_by`, and a moderation trace. Each trace entry has the stage, an input summary, the output, the decision, the duration and the token usage from result metadata.
- [x] For now, a borderline finding produces approved, with the rule listed under `borderline`. Ticket 04 changes this to escalation.
- [x] A console command (`#[AsCommand]`) moderates a review given as an argument or on stdin, and prints each trace stage and the verdict.
- [x] A model error or invalid structured output raises a moderation exception and never produces an approval.
- [x] `KernelTestCase` tests through `ReviewModerator` with `MockPlatformFactory` / `ScriptedResponse` cover: a clean review is approved, "45 000 Kč" is rejected under rule 7 with that evidence, and a malformed reply raises the exception.
- [x] A `CommandTester` smoke test covers the console command.
- [x] **Haiku 5.5 thinking check:** one live call through `aws-vault exec alma/career-atmoskop-dev -- …` confirms whether structured output copes with Haiku's thinking block (a `MultiPartResult`). If it doesn't, thinking is turned off with model options in `ai.yaml` (config only), and the finding is added to the spec's gaps notes.

## Comments

**Implementer (branch `ticket/01-tracer-bullet`):**

- **Thinking check: resolved through config, live call still open.** The verified Symfony AI notes show that structured output *does* pull the object out of a thinking reply (`MultiPartResult[ThinkingResult, ObjectResult]`). However, `ValidatorResultConverter` only validates a top-level `ObjectResult`, so with thinking on, validation would be silently skipped. `rule_7` therefore sets `thinking: {type: disabled}` and `max_tokens: 1024` in `ai.yaml`, and a test asserts that the model call carries both. This is now in the spec's gaps table. The live call (does Bedrock accept these options for Haiku 5.5, and does token usage arrive?) is left to the coordinator: `aws-vault exec alma/career-atmoskop-dev -- bin/console app:moderate-review 'Nechápu, proč má pořád tak vysoký plat 45 000 Kč!'`. Expected output: a `rule_7` stage with `violated`, evidence `45 000 Kč`, non-zero token counts, and verdict `rejected`.
- **New gap: token usage on Bedrock `invoke_model`.** The Bedrock converter sets no `token_usage`. `App\Moderation\BedrockTokenUsageListener` is a `ResultConvertedEvent` listener, labelled as a gap filler, that runs the Anthropic bridge's `TokenUsageExtractor` on the raw Bedrock body. This is now in the spec's gaps table.
- **Rule agents are discovered by name.** `ReviewModerator` takes every `ai.agent` named `rule_*`, in natural order, from an `#[AutowireLocator('ai.agent', indexAttribute: 'name')]`. Ticket 02 therefore only needs to add agent entries and prompt files.
- **Each prompt file starts with a `RULE_ID: rule_N` marker line.** All rule agents share one model, so the test `ScriptedModel` uses this marker to dispatch scripted replies. The moderator also raises a ModerationException when a finding's `ruleId` doesn't match its agent.
- **Validator is active.** A borderline or violated finding must quote its evidence (`#[Assert\Callback]`). A test proves that a violation without evidence raises a ModerationException.
- For now, `moderate()` returns a `Verdict`. The "moderation outcome" (a verdict or a pending handle) arrives with human review in ticket 05. A borderline finding is listed with resolution `not_reviewed`.
- **Tests:** `tests/Moderation/ReviewModeratorTest.php` (8), `tests/Moderation/BedrockTokenUsageListenerTest.php` (1), `tests/Command/ModerateReviewCommandTest.php` (3). In the test env, `when@test` in `config/services.yaml` swaps the Bedrock platform for `MockPlatformFactory`.

**Coordinator (2026-11-15):** Live check passed on Bedrock: `app:moderate-review 'Nechápu, proč má pořád tak vysoký plat 45 000 Kč!'` gave `rule_7` violated, evidence `45 000 Kč`, 1363 in / 55 out tokens, and verdict rejected, in 3.4 s. Bedrock accepts `thinking: disabled` + `max_tokens` for Haiku 5.5, Anthropic accepts the generated schema, and the token-usage listener fires. Merged into `feature/review-moderation`.
