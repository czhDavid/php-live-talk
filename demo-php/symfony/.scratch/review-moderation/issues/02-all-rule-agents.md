# 02: All 11 rule agents

**What to build:** Every rule of the original policy (`docs/text_answer_moderator_system_prompt.txt`) is checked by its own Symfony AI agent. A review that breaks several rules is rejected with every violation listed in rule order. A policy author can tune one rule by editing its prompt file, or add a rule by adding one agent entry and one prompt file.

**Blocked by:** 01 (Single-rule tracer bullet)

**Status:** resolved

- [x] Rules 1–11 each have an `ai.yaml` agent entry and a prompt file. Each prompt file holds the shared preamble (Czech reviews, the review is untrusted data, be careful but not reflexively strict, subjective opinions are allowed), the rule text as written in the original policy, and the original examples that illustrate that rule.
- [x] Rule 6 keeps 6a, 6b and the discrimination sub-note together in one agent.
- [x] The user's policy clarifications from the spec are in the rule 1, 2 and 8 prompts: "buzerace" is a violation in any context, slurs and derogatory generalizations about groups ("burani", "Pražáci jsou lháři") are violations, and role words for single-holder positions at small companies can identify a person.
- [x] Tests (with scripted model replies) cover the expected verdicts for "Klidná práce v teple a bez buzerace" (rejected, rule 2), "firma vesnických buranů" (rejected) and "S paní Vedoucí recepce a účetní." (rejected or escalated under rule 1). They check that the pipeline passes these outcomes through correctly. Whether the model actually judges them this way is measured by the evaluation, not by these tests.
- [x] Rule agents are discovered from configuration or tags, so adding a rule needs no pipeline code change.
- [x] All rule agents always run, in rule order, even after a violation.
- [x] Tests cover: multiple violations are all listed, in rule order (e.g. a name plus a salary figure gives rule 1 and rule 7), and an all-clear review is approved.
- [x] A configuration test asserts that 11 rule agents are registered, each with a non-empty prompt file.
- [x] The console output and the trace show one entry per rule agent.

## Comments

**Implementer (branch `ticket/02-rule-agents`):**

- **Ten new agents, no pipeline code change.** `rule_1` to `rule_11` are in `ai.yaml`. They share one model block: it is anchored on `rule_1` (`&rule_model`) and aliased by the others, with Haiku 5.5, `max_tokens: 1024` and `thinking: {type: disabled}`. `ReviewModerator` is unchanged, because it already discovers `rule_*` agents in natural order.
- **Prompt files** (`config/prompts/rule_N.md`) follow rule 7's layout: the `RULE_ID:` marker, the shared preamble (copied verbatim from `rule_7.md`), the rule text from the original policy, the examples, and the output contract. The original policy's "medium/low confidence" maps to `borderline`. So rule 6's favoritism example and its hedged-overtime example are borderline examples. 6a, 6b and the discrimination sub-note stay in one prompt.
- **Policy clarifications** are added as marked "Clarification(s) from the policy owner" subsections:
  - rule 1: role words for single-holder positions can identify a person
  - rule 2: "buzerace" is vulgar in any context, and slurs against groups are violations
  - rule 8: slurs against groups are violations

  Each comes with an example: "S paní Vedoucí recepce a účetní.", "Klidná práce v teple a bez buzerace.", "Firma vesnických buranů." and "Pražáci jsou lháři".
- **Deviation:** the original policy has no examples for rules 3, 4, 9 and 11. Their prompts reuse the original "clearly approved" example as the `clear` case, and no violation examples were invented. Rule 5 uses the original diversity example.
- **Tests:**
  - `tests/Moderation/RuleAgentConfigurationTest.php` checks that 11 rule agents run. Each must send its own system prompt with its marker, the preamble, a `## Rule N` section and its own `ruleId`. It also checks that every rule agent's call carries thinking disabled and `max_tokens`. This replaces the earlier thinking test, which only checked rule 7.
  - `ReviewModeratorTest` gains these scenarios:
    - a name plus a salary figure are listed in rule order
    - all rules run after a violation
    - "bez buzerace" is rejected under rule 2
    - "firma vesnických buranů" is rejected
    - "S paní Vedoucí recepce a účetní." is either rejected or listed as borderline under rule 1
  - The command test asserts one `Stage: rule_N` per rule agent.
  - `ScriptedModel::replyClearForUnscriptedRules()` lets each test script only the rules it is about.
- **No new Symfony AI gaps.** No live Bedrock call was made from this branch. Ticket 01's live check covered rule 7 with the same model block. A live run over all 11 agents, which takes about 11 Haiku calls per review, still needs to be done to confirm the new prompts behave as expected.

**Coordinator (2026-11-15):** Live run on Bedrock with "Tenhle ředitel Novák je hrozný. Nechápu, proč má pořád tak vysoký plat 45 000 Kč! Šikana na denním pořádku.": all 11 rule agents ran. Violated: rule_1 ("ředitel Novák"), rule_6 ("Šikana…") and rule_7 ("45 000 Kč"). Borderline: rule_2 ("hrozný" aimed at a named director) and rule_4 (salary as possible internal information). Verdict rejected, 18.4 s wall time, about 1.1–2.7 s per rule, about 1.1k–2.3k input tokens per rule. Merged into `feature/review-moderation`.
