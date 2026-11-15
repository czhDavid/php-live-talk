# 03: Guardrail and empty-review shortcut

**What to build:** Hostile reviews never reach a policy agent. Blatant injection text is stopped by a deterministic check with no model call. Subtler attempts are caught by a dedicated guardrail agent whose context contains no moderation policy, and rejected before any rule agent runs. Empty or "no opinion" reviews are approved straight away. Symfony AI has no guardrail feature, so this ticket fills a gap and says so.

**Blocked by:** 01 (Single-rule tracer bullet)

**Status:** ready-for-agent

- [ ] A deterministic injection pattern check catches markers such as "ignore previous instructions", fake system or role markers, and requests to output JSON. It is implemented as a Symfony AI input processor (`#[AsInputProcessor]`) and attached to every policy agent. It also runs as the pipeline's first step.
- [ ] A guardrail agent (`ai.yaml`, Haiku 5.5, an injection-only prompt file with no policy text) returns structured output: `injection` / `suspicious` / `clean`, plus evidence.
- [ ] On `injection`: the verdict is rejected with `decided_by: guardrail`, and no rule agent is called.
- [ ] On `suspicious`: recorded in the trace, and the pipeline continues for now. Ticket 05 routes it to human review.
- [ ] Empty or "no opinion" reviews (the original policy's examples: "s ničím", "nevybavuji si", "nic mě nenapadá"…) are approved and no rule agent is called.
- [ ] Code comments mark the guardrail as filling a Symfony AI gap, and the spec's gaps table is updated if anything differs.
- [ ] Tests cover: a blatant injection is stopped with no model call, a model-detected injection is rejected by the guardrail with zero rule agent calls, an empty review is approved with zero rule agent calls, and a clean review passes through.
- [ ] A configuration test asserts that every policy agent has the injection input processor attached.
