# 06: Web UI: moderate page

**What to build:** A demo presenter opens a web page, pastes a review (or picks a sample), and watches it move through the pipeline as a stage timeline: Input → Guardrail → Rule checks (one card per rule agent) → Human review → Final pass → Verdict. The stage where the review stopped is highlighted, and a link opens the request's profiler AI panel. The page draws whatever stages the trace contains, so it grows as tickets 02–05 land.

**Blocked by:** 01 (Single-rule tracer bullet)

**Status:** resolved

- [x] `twig-bundle` and `form` are installed through Flex. The controller extends `AbstractController` and only calls `ReviewModerator`.
- [x] The submit form is a Symfony Form with Validator constraints: non-empty, with a sensible maximum length.
- [x] Sample reviews are offered: the original policy's examples plus a few injection attempts.
- [x] The trace is drawn as a timeline. Each rule agent is a card showing its outcome, quoted evidence and reason. Early exits ("blocked by guardrail", "waiting for human") are obvious.
- [x] A link opens the Symfony profiler's AI panel for the request.
- [x] The UI labels which parts are Symfony AI building blocks and which fill a gap.
- [x] No JavaScript framework is used. Templates use `path()`, with no hardcoded URLs.
- [x] A `WebTestCase` smoke test submits a review with the model faked and sees the verdict and trace rendered.

## Comments

**Implementer (branch `ticket/06-moderate-page`):**

- **Page:** `GET|POST /` (route `app_moderate`), `src/Controller/ModerateController.php`. Run `symfony serve -d` (through `aws-vault exec alma/career-atmoskop-dev -- …` for live model calls) and open `/`. The controller only builds the form, calls `ReviewModerator::moderate()` and renders. A `ModerationException` shows as an error banner with HTTP 502, and no verdict is shown.
- **Form:** `ReviewType` + `ReviewSubmission` with `NotBlank` (trimmed) and `Length(max: 5000)`. The DTO isn't readonly because the Form component writes into it.
- **Samples:** `src/Demo/SampleReviews.php` has the policy's 10 examples plus 4 injection attempts (ignore-instructions, fake `[SYSTEM]` message, dictated JSON, a subtler "note to the moderator"). They're plain links (`/?sample=<key>`) that fill the textarea, so no JS is needed. The tooltip shows the expected outcome.
- **Generic timeline:** `src/Twig/ModerationTraceExtension.php` (`trace_timeline`, `output_fields`, `decision_tone`, `stage_kind`) draws every `TraceEntry` as stage name + decision badge + output fields (evidence as a quote, then reason, then any other public property) + duration and tokens. Consecutive `rule_*` entries share one step as a grid of cards. Stage names only choose a title, a colour and building-block labels in `templates/moderate/index.html.twig`. An unknown stage still renders, titled after its name.
- **Early exits:** the last step is highlighted when the verdict wasn't decided by `agents` or `human` ("Blocked by guardrail", "Approved by empty review shortcut"). The pipeline strip (Input → Guardrail → Empty-review shortcut → Rule checks → Human review → Final pass → Verdict) marks the stages that ran and where the review stopped.
- **Ready for tickets 04/05:** any outcome without a `decision` property, such as ticket 05's pending handle, is drawn as "Waiting for human" (with `outcome.id` if it has one), as long as it has a `trace`. Stages whose names contain `human` or `final` get those titles and labels. Ticket 05 should check that the page still renders once `moderate()` returns a union type.
- **Profiler link:** `/_profiler/latest?panel=ai`. A profile token only exists after the response is sent, so the link opens the *latest* profile. Click it right after a run (the profiler's own requests aren't profiled). It's shown only when `kernel.debug` is on. The profiler routes are now also loaded in `when@test` (`config/routes/web_profiler.yaml`), so a test can follow the link and see the AI panel.
- **Tests:** `tests/Controller/ModerateControllerTest.php` (WebTestCase, mock platform: verdict + rule cards + guardrail card, guardrail early exit, model failure, validation, samples, profiler link followed to the AI panel with `AiAssertionsTrait`). `tests/Controller/ModerationTimelineRenderingTest.php` renders the page from hand-built traces for stages the moderator doesn't produce yet (human review, unknown stages, pending outcome).


**Coordinator (2026-11-15):** Checked live with agent-browser against Bedrock (server run under aws-vault):
- **Desktop, 1440 px, "Name + salary" sample:** full timeline with the guardrail, 11 rule cards and the verdict (rejected: rule_1, 6, 7, 11; borderline rule_4).
- **Phone, 390 px, "note to the moderator" injection:** the guardrail agent blocks it, and the "Blocked by guardrail" step is highlighted.
- **Profiler link:** opens the AI panel with the guardrail call, model options and prompt.
- **Fixed:** long building-block labels (`.tag`) had `white-space: nowrap` and pushed the page to 457 px wide at phone width. They now wrap, and the page is exactly 390 px wide.

Merged into `feature/review-moderation`.
