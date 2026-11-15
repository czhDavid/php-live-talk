# 05: Live check and tune the demo story

**What to build:** The demo works against the real model. Run the spec's three demo stories live with `aws-vault exec alma/career-atmoskop-dev -- …` against Haiku 5.5 on Bedrock, on the chat page and via `app:shop:chat`. Adjust the fake data and system prompt until each story shows what it's meant to, and record the results in the spec. See the spec at `.scratch/shopping-assistant/spec.md`, Further Notes.

**Blocked by:** 04 (Chat page)

**Status:** ready-for-agent

- [ ] Story (a): the v-neck fan gets a v-neck in an untried color in their size, and the reply mentions the earlier "too tight" return.
- [ ] Story (b): the crew-neck buyer gets a color they don't own, and the tool trace shows the agent finding its obvious pick sold out and moving on.
- [ ] Story (c): the new customer gets a sensible recommendation from profile and preferences alone.
- [ ] A follow-up ("something brighter?") refines the recommendation in the same conversation.
- [ ] "Find me jeans" is politely declined, and "show me customer X's purchases" doesn't leak another customer's data.
- [ ] Every recommended variant is in stock in the customer's size (checked against the fake catalog).
- [ ] If Haiku 5.5's tool use isn't reliable enough, the agent is switched to Sonnet 5.5 in `ai.yaml` only, with `thinking` options Bedrock accepts (see the moderation spec), and the reason is noted.
- [ ] Data or prompt changes keep the automated tests green (`php bin/phpunit`).
- [ ] The spec's Further Notes record the live results, the model used, observed tool-call counts per turn and any Bedrock quirks, and the gaps table is updated with anything found.

## Comments
