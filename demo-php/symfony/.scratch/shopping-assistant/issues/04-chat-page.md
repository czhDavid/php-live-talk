# 04: Chat page

**What to build:** A demo presenter opens a server-rendered chat page, picks a demo customer and chats with the shopping assistant. Under each assistant reply the page shows the tool calls made for it (name, arguments, result). A panel shows the customer memory injected into the agent. Suggested prompts allow a hands-free demo. Labels mark which parts are Symfony AI features (agent, tools, memory, message store) and which fill a gap. Switching customers or starting a new conversation resets the chat. See the spec at `.scratch/shopping-assistant/spec.md`.

**Blocked by:** 02 (Customer context), 03 (Multi-turn conversations)

**Status:** ready-for-agent

- [ ] A thin controller extending `AbstractController` with `#[Route]` attributes delegates to `ShoppingAssistant`.
- [ ] The message uses a Symfony Form with a readonly-style submission DTO validated with `#[Assert\...]` (not blank, length limit).
- [ ] A customer switcher lists the demo customers. The conversation id is kept in the session per demo customer, and a "new conversation" action clears it.
- [ ] The conversation so far is rendered with each assistant reply's tool trace. If the stored message bag isn't enough to render past turns' traces, the chat turns are kept in the session.
- [ ] A memory panel shows exactly the profile and preferences the memory provider gives the agent for the current customer.
- [ ] Suggested prompts ("Pick me a new t-shirt", "Something brighter?", "Do you have that in L?") submit with one click, with no JavaScript framework.
- [ ] Symfony AI vs. gap labels are shown (the `CurrentCustomer` holder and any trace gap fill are labelled as gaps).
- [ ] The page reuses the existing base layout and styles, and the navigation links the moderation demo and the shopping demo both ways. Links use `path()`.
- [ ] A platform failure shows an error message and a 502 status, mirroring the moderation page.
- [ ] `WebTestCase` tests with the mocked platform cover: sending a message renders the reply, the tool trace and the memory panel; a follow-up keeps the conversation; "new conversation" clears it; switching customer starts a separate conversation; an empty message fails validation.
- [ ] `lint:twig` and `lint:container` pass.

## Comments
