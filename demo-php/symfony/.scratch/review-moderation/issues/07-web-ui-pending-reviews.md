# 07: Web UI: pending reviews page

**What to build:** A demo presenter plays the human moderator live. They see the pending reviews, open one to see the review text, the guardrail result and every rule finding (borderline ones highlighted), and resolve it with a form. The resulting verdict and full trace are shown on the same timeline view as the moderate page.

**Blocked by:** 05 (Human review: pause and resume), 06 (Web UI: moderate page)

**Status:** ready-for-agent

- [ ] The pending list page shows every waiting review.
- [ ] The detail page shows the review, the guardrail result and all findings, with borderline findings highlighted.
- [ ] The resolve form (Symfony Form) takes a decision per borderline rule or a whole-review approve/reject, plus an optional note. It calls `ReviewModerator::resolve`.
- [ ] After resolving, the verdict is shown with its trace. The review disappears from the pending list.
- [ ] Resolving an already-resolved review shows a clear error message instead of crashing.
- [ ] `WebTestCase` smoke tests cover the list → resolve → verdict flow with the model faked.
