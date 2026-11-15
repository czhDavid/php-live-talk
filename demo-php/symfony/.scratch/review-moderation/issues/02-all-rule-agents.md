# 02: All 11 rule agents

**What to build:** Every rule of the original policy (`docs/text_answer_moderator_system_prompt.txt`) is checked by its own Symfony AI agent. A review that breaks several rules is rejected with every violation listed in rule order. A policy author can tune one rule by editing its prompt file, or add a rule by adding one agent entry and one prompt file.

**Blocked by:** 01 (Single-rule tracer bullet)

**Status:** ready-for-agent

- [ ] Rules 1–11 each have an `ai.yaml` agent entry and a prompt file. Each prompt file holds the shared preamble (Czech reviews, the review is untrusted data, be careful but not reflexively strict, subjective opinions are allowed), the rule text as written in the original policy, and the original examples that illustrate that rule.
- [ ] Rule 6 keeps 6a, 6b and the discrimination sub-note together in one agent.
- [ ] The user's policy clarifications from the spec are in the rule 1, 2 and 8 prompts: "buzerace" is a violation in any context, slurs and derogatory generalizations about groups ("burani", "Pražáci jsou lháři") are violations, and role words for single-holder positions at small companies can identify a person.
- [ ] Tests (with scripted model replies) cover the expected verdicts for "Klidná práce v teple a bez buzerace" (rejected, rule 2), "firma vesnických buranů" (rejected) and "S paní Vedoucí recepce a účetní." (rejected or escalated under rule 1). They check that the pipeline passes these outcomes through correctly. Whether the model actually judges them this way is measured by the evaluation, not by these tests.
- [ ] Rule agents are discovered from configuration or tags, so adding a rule needs no pipeline code change.
- [ ] All rule agents always run, in rule order, even after a violation.
- [ ] Tests cover: multiple violations are all listed, in rule order (e.g. a name plus a salary figure gives rule 1 and rule 7), and an all-clear review is approved.
- [ ] A configuration test asserts that 11 rule agents are registered, each with a non-empty prompt file.
- [ ] The console output and the trace show one entry per rule agent.
