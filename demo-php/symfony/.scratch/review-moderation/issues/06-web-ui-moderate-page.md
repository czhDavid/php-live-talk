# 06: Web UI: moderate page

**What to build:** A demo presenter opens a web page, pastes a review (or picks a sample), and watches it move through the pipeline as a stage timeline: Input → Guardrail → Rule checks (one card per rule agent) → Human review → Final pass → Verdict. The stage where the review stopped is highlighted, and a link opens the request's profiler AI panel. The page draws whatever stages the trace contains, so it grows as tickets 02–05 land.

**Blocked by:** 01 (Single-rule tracer bullet)

**Status:** ready-for-agent

- [ ] `twig-bundle` and `form` are installed through Flex. The controller extends `AbstractController` and only calls `ReviewModerator`.
- [ ] The submit form is a Symfony Form with Validator constraints: non-empty, with a sensible maximum length.
- [ ] Sample reviews are offered: the original policy's examples plus a few injection attempts.
- [ ] The trace is drawn as a timeline. Each rule agent is a card showing its outcome, quoted evidence and reason. Early exits ("blocked by guardrail", "waiting for human") are obvious.
- [ ] A link opens the Symfony profiler's AI panel for the request.
- [ ] The UI labels which parts are Symfony AI building blocks and which fill a gap.
- [ ] No JavaScript framework is used. Templates use `path()`, with no hardcoded URLs.
- [ ] A `WebTestCase` smoke test submits a review with the model faked and sees the verdict and trace rendered.
