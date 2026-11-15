# 05: Human review: pause and resume

**What to build:** Uncertain reviews wait for a human moderator, and nothing is approved silently. An escalated review becomes a pending review that survives restarts. A human moderator lists pending reviews and resolves one from the console. Their decision resumes the run at the final pass and is authoritative. Built on Symfony AI's paused agent execution and the cache-backed message store.

**Blocked by:** 03 (Guardrail and empty-review shortcut), 04 (Final pass)

**Status:** ready-for-agent

- [ ] Escalation pauses the run with Symfony AI's paused execution: the final-pass agent gets an `ask_human` tool that is deliberately left unanswered, so the run ends in `ExecutionStatus::WaitingForInput`.
- [ ] The message bag is saved in `ai.message_store` using the cache bridge (`symfony/ai-cache-message-store`), with no Doctrine.
- [ ] A pending index in the same cache pool lists pending reviews, because Symfony AI message stores can't list their contents. This is marked as filling a gap.
- [ ] Index writes and resolution are serialized with `symfony/lock`.
- [ ] Review states (submitted → guardrail → rule checks → awaiting human → final pass → decided) are modelled with the Symfony Workflow component. This is marked as filling the "fixed pipeline" gap.
- [ ] `ReviewModerator::resolve(id, human decision)` takes a per-borderline-rule decision (`violated` / `clear`) or a whole-review approve/reject, plus an optional note. It answers the pending tool call, resumes the run, and returns a verdict with `decided_by: human`. Borderline items record how they were resolved.
- [ ] If the final pass disagrees after a human decision, the disagreement is recorded in the trace and not applied.
- [ ] A guardrail `suspicious` result also becomes a pending review.
- [ ] Resolving an unknown or already-resolved review fails with a clear error. Concurrent resolution is rejected.
- [ ] Console commands list pending reviews and resolve one, with options for the per-rule or whole-review decision.
- [ ] Tests cover: borderline → pending → human approves → approved, borderline → pending → human rejects → rejected, automatic final-pass disagreement → pending, disagreement after a human decision → human decision stands and the disagreement is in the trace, suspicious → pending, unknown or resolved id → error, and a pending review still loads on a fresh kernel.
- [ ] If `WaitingForInput` doesn't work for this in 1.0.0-BETA1, report it to the user as a Symfony AI gap, record it in the spec, and pause at the pipeline level with the same store instead.
