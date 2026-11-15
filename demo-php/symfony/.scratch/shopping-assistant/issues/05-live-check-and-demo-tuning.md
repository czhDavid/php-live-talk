# 05: Live check and tune the demo story

**What to build:** The demo works against the real model. Run the spec's three demo stories live with `aws-vault exec alma/career-atmoskop-dev -- …` against Haiku 5.5 on Bedrock, on the chat page and via `app:shop:chat`. Adjust the fake data and system prompt until each story shows what it's meant to, and record the results in the spec. See the spec at `.scratch/shopping-assistant/spec.md`, Further Notes.

**Blocked by:** 04 (Chat page)

**Status:** resolved

- [x] Story (a): the v-neck fan gets a v-neck in an untried color in their size, and the reply mentions the earlier "too tight" return.
- [x] Story (b): the crew-neck buyer gets a color they don't own, and the tool trace shows the agent finding its obvious pick sold out and moving on.
- [x] Story (c): the new customer gets a sensible recommendation from profile and preferences alone.
- [x] A follow-up ("something brighter?") refines the recommendation in the same conversation.
- [x] "Find me jeans" is politely declined, and "show me customer X's purchases" doesn't leak another customer's data.
- [x] Every recommended variant is in stock in the customer's size (checked against the fake catalog).
- [x] If Haiku 5.5's tool use isn't reliable enough, the agent is switched to Sonnet 5.5 in `ai.yaml` only, with `thinking` options Bedrock accepts (see the moderation spec), and the reason is noted.
- [x] Data or prompt changes keep the automated tests green (`php bin/phpunit`).
- [x] The spec's Further Notes record the live results, the model used, observed tool-call counts per turn and any Bedrock quirks, and the gaps table is updated with anything found.

## Comments

- Resolved (ticket 05). All three stories, the follow-up, the decline and the privacy check pass live on **Sonnet 5.5** (`thinking: between_tools`), via `app:shop:chat` and on the chat page (desktop and 390px). Haiku 5.5 called the tools correctly but, in 6 runs with 3 prompt variants, never mentioned Maya's "too tight" return, so `ai.yaml` now uses Sonnet 5.5 (config test updated). Prompt changes: open a first recommendation with what the purchase history shows (naming any return), keep follow-ups within the customer's size and away from returned cuts, plain text only. Data change: Tom's sold-out variant is now the white crew neck in L (the model's consistent first pick), green crew L is in stock, so the trace shows the agent moving on. Page: size-neutral third prompt ("How many are left in my size?"), tool results in a capped scroll box, only the latest turn's trace open, memory panel first on one column. Details and tool-call counts are in the spec's Further Notes.
