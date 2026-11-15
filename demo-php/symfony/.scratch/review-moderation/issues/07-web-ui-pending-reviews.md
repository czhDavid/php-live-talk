# 07: Web UI: pending reviews page

**What to build:** A demo presenter plays the human moderator live. They see the pending reviews, open one to see the review text, the guardrail result and every rule finding (borderline ones highlighted), and resolve it with a form. The resulting verdict and full trace are shown on the same timeline view as the moderate page.

**Blocked by:** 05 (Human review: pause and resume), 06 (Web UI: moderate page)

**Status:** resolved

- [x] The pending list page shows every waiting review.
- [x] The detail page shows the review, the guardrail result and all findings, with borderline findings highlighted.
- [x] The resolve form (Symfony Form) takes a decision per borderline rule or a whole-review approve/reject, plus an optional note. It calls `ReviewModerator::resolve`.
- [x] After resolving, the verdict is shown with its trace. The review disappears from the pending list.
- [x] Resolving an already-resolved review shows a clear error message instead of crashing.
- [x] `WebTestCase` smoke tests cover the list → resolve → verdict flow with the model faked.

## Comments

**Implementer (branch `ticket/07-pending-page`):**

- **Pages:** `GET /pending` (`app_pending_reviews`) lists every waiting review (reason, provisional decision, excerpt, borderline rule ids, id). `GET|POST /pending/{id}` (`app_pending_review`) shows the review on the shared stage timeline (guardrail, all 11 rule cards, the paused human-review step) with the resolve form inside the "Waiting for human" step. `src/Controller/PendingReviewsController.php` only calls `ReviewModerator::pendingReviews()` and `resolve()`. The header now links Moderate and Pending reviews.
- **Shared timeline:** the trace section of `moderate/index.html.twig` moved, unchanged, into `templates/moderate/_trace.html.twig`, which both pages include. Borderline rule cards get an `is-borderline` outline on both pages. On the moderate page, the "Waiting for human" card now has a "Decide it as the human moderator" link to the resolve page, plus a link to the list.
- **Form:** `ResolveReviewType` + `ResolveReviewSubmission`. There is one radio group (violated/clear) per borderline rule, with its evidence and reason, plus an optional note (max 2000). The pressed button picks the kind of decision, so no JS is needed. "Resolve rule by rule" runs the `per_rule` validation group, which requires every borderline rule. "Approve whole review" and "Reject whole review" ignore any rule radios. A suspicious review (or one with no borderline rules) gets no rule fields and no per-rule button, which matches `app:resolve-review`.
- **Errors:** `PendingReviewException` from `resolve()` (being resolved by someone else, or already resolved in a race) is shown as a banner with HTTP 409, and the form stays. `ModerationException` from the final pass gives 502, with "still pending". An id that is no longer pending (for example, a stale form resubmitted after resolving) renders "was already resolved, or there is no such review" with 404. The controller can't tell those two apart without a domain change, so I didn't make one to stay inside the web layer.
- **After resolving:** the same page renders a "Resolved" banner, the verdict (`decided by human`, per-rule resolutions) and the full trace, including the human decision (with the note) and the resumed final pass. The list no longer contains it.
- **Phone width:** rendered pages checked at 390 px (detail, failed validation, empty list): `scrollWidth` is 390. Ids and code wrap (`overflow-wrap: anywhere`), and buttons and radio rows wrap.
- **Tests:** `tests/Controller/PendingReviewsControllerTest.php` (10 tests, WebTestCase, scripted model) covers the empty list, list → detail link, detail contents and borderline highlight, list → per-rule resolve → verdict + trace → empty list, a missing per-rule decision (422), approve-whole ignoring radios, suspicious whole-only, already resolved, being resolved (lock held, 409, still pending), and the moderate page → resolve link. Full suite: 105 green.

**Coordinator (2026-11-15):** Checked live in the browser with agent-browser, against Bedrock:
1. "Technický ředitel je zloděj a krade firmě peníze, jinak fajn kolektiv." on `/` paused as "Waiting for human" (rule_1 and rule_6 borderline; the final-pass agent called `ask_human` itself).
2. "Decide it as the human moderator →" opened `/pending/{id}`, showing radio pairs for both rules.
3. rule_1 violated + rule_6 clear + note → "Resolved: rejected, decided by human", with the human decision and the agreeing final pass in the trace.
4. `/pending` then showed "No reviews are waiting for a human."

Merged into `feature/review-moderation`.
