# 01: Single-rule tracer bullet

**What to build:** A moderation operator can moderate a review from the console and get a verdict, produced by one Symfony AI rule agent (rule 7, salary figures) running on Bedrock Haiku 5.5. This proves the whole stack end to end: `ReviewModerator`, agent config in `ai.yaml` with a prompt file, structured output into a readonly rule-finding DTO, verdict assembly in code, a moderation trace, a console command, and a test that uses Symfony AI's mocks. Every later ticket widens this path. See the spec at `.scratch/review-moderation/spec.md`.

**Blocked by:** None (can start immediately)

**Status:** ready-for-agent

- [ ] `symfony/test-pack` is installed through Flex, and `php bin/phpunit` runs.
- [ ] A rule-7 agent is declared in `ai.yaml` on `bedrock.default` / `claude-haiku-5-5`. Its system prompt is loaded from a prompt file containing the shared preamble, the rule text and rule 7's examples from the original policy.
- [ ] The agent returns a rule finding as Symfony AI structured output, validated by Validator: rule id, outcome `clear` / `borderline` / `violated`, verbatim evidence, and reason.
- [ ] `ReviewModerator::moderate(review)` returns a verdict with `decision` (approved / rejected), `violations`, `borderline`, `decided_by`, and a moderation trace. Each trace entry has the stage, an input summary, the output, the decision, the duration and the token usage from result metadata.
- [ ] For now, a borderline finding produces approved, with the rule listed under `borderline`. Ticket 04 changes this to escalation.
- [ ] A console command (`#[AsCommand]`) moderates a review given as an argument or on stdin, and prints each trace stage and the verdict.
- [ ] A model error or invalid structured output raises a moderation exception and never produces an approval.
- [ ] `KernelTestCase` tests through `ReviewModerator` with `MockPlatformFactory` / `ScriptedResponse` cover: a clean review is approved, "45 000 Kč" is rejected under rule 7 with that evidence, and a malformed reply raises the exception.
- [ ] A `CommandTester` smoke test covers the console command.
- [ ] **Haiku 5.5 thinking check:** one live call through `aws-vault exec alma/career-atmoskop-dev -- …` confirms whether structured output copes with Haiku's thinking block (a `MultiPartResult`). If it doesn't, thinking is turned off with model options in `ai.yaml` (config only), and the finding is added to the spec's gaps notes.
