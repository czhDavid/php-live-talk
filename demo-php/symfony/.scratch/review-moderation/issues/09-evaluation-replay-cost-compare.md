# 09: Evaluation: record/replay, cost, compare runs

**What to build:** A policy author pays for a full live evaluation once. Model responses are recorded with Symfony AI's recording support, and later runs re-score from the recording with no model calls. Each run reports what it costs (tokens, estimated cost, latency). Two runs can be compared to see which examples changed outcome after a prompt change.

**Blocked by:** 08 (Evaluation core)

**Status:** ready-for-agent

- [ ] The evaluation command has `live`, `record` and `replay` modes, using the platform's recording support (`RecordingProvider` / `Cassette`), not a custom recorder.
- [ ] Replay makes no live model calls. Replay when the prompts have changed is detected and refused with a clear message.
- [ ] Per review and in total, the report includes token usage (from Symfony AI result metadata), estimated cost (per-model prices in configuration) and latency at p50 and p95.
- [ ] A compare command takes two run reports and lists the examples whose outcome changed, plus the metric deltas.
- [ ] Tests cover: replay mode makes zero live calls, cost and latency aggregation match hand-calculated values, and compare lists the changed examples.
