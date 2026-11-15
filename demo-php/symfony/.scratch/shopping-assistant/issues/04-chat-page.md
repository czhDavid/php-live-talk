# 04: Chat page

**What to build:** A demo presenter opens a server-rendered chat page, picks a demo customer and chats with the shopping assistant. Under each assistant reply the page shows the tool calls made for it (name, arguments, result). A panel shows the customer memory injected into the agent. Suggested prompts allow a hands-free demo. Labels mark which parts are Symfony AI features (agent, tools, memory, message store) and which fill a gap. Switching customers or starting a new conversation resets the chat. See the spec at `.scratch/shopping-assistant/spec.md`.

**Blocked by:** 02 (Customer context), 03 (Multi-turn conversations)

**Status:** resolved

- [x] A thin controller extending `AbstractController` with `#[Route]` attributes delegates to `ShoppingAssistant`.
- [x] The message uses a Symfony Form with a readonly-style submission DTO validated with `#[Assert\...]` (not blank, length limit).
- [x] A customer switcher lists the demo customers. The conversation id is kept in the session per demo customer, and a "new conversation" action clears it.
- [x] The conversation so far is rendered with each assistant reply's tool trace. If the stored message bag isn't enough to render past turns' traces, the chat turns are kept in the session.
- [x] A memory panel shows exactly the profile and preferences the memory provider gives the agent for the current customer.
- [x] Suggested prompts ("Pick me a new t-shirt", "Something brighter?", "Do you have that in L?") submit with one click, with no JavaScript framework.
- [x] Symfony AI vs. gap labels are shown (the `CurrentCustomer` holder and any trace gap fill are labelled as gaps).
- [x] The page reuses the existing base layout and styles, and the navigation links the moderation demo and the shopping demo both ways. Links use `path()`.
- [x] A platform failure shows an error message and a 502 status, mirroring the moderation page.
- [x] `WebTestCase` tests with the mocked platform cover: sending a message renders the reply, the tool trace and the memory panel; a follow-up keeps the conversation; "new conversation" clears it; switching customer starts a separate conversation; an empty message fails validation.
- [x] `lint:twig` and `lint:container` pass.
- [x] (Added from ticket 02's finding) A conversation is bound to the customer who started it: `ShoppingAssistant` records the owner in the stored message bag's metadata and refuses to continue another customer's conversation with a domain exception, before any model call. Covered by a service test.

## Comments

- Resolved. `ShopController` (`/shop` redirects to the first demo customer, `GET|POST /shop/{customer}`, `POST /shop/{customer}/new`) delegates to `ShoppingAssistant`; success redirects (POST/redirect/GET). Form: `ChatType` + `ChatSubmission` (`NotBlank` with trim, `Length(max: 1000)`), 422 on invalid. `App\Shopping\Web\SessionConversations` keeps the `ChatExchange` values (message + `ChatTurn`) per customer in the session; the conversation id is the last turn's. Past turns render from the session, not the stored bag, because the failure flag isn't in the bag (labelled as a gap). Memory panel: `ShoppingAssistant::memoryOf()` → `CustomerMemoryProvider::memoryOf(Customer)`, the same text `load()` returns; the test asserts the panel text is contained in the system prompt sent to the model. Suggested prompts are one tiny `<form>` per prompt posting `chat[message]` (no JS). Errors: `ShoppingAssistantException` → 502, `UnknownCustomerException` → 404, `ConversationOfAnotherCustomerException` → 409 and the session conversation is dropped. Nav link "Shopping assistant" added to `base.html.twig`, so both demos link each other.
- Customer binding: `ShoppingAssistant` loads the stored bag through `#[Target('shopping_conversations')] MessageStoreInterface`; a non-empty stored conversation whose `customer_id` metadata isn't the current customer throws `ConversationOfAnotherCustomerException` (also caught by `app:shop:chat`). The owner is put on the input bag's metadata; `Agent::continueStored()` merges it into the stored bag, which the cache store saves. Marked as a Symfony AI gap fill (the message store has no notion of an owner) and added to the spec's gaps table.
- Changed: the `cache.shopping_conversations` pool is now filesystem in the test env too. The array adapter is reset by `kernel.reset` between requests, so a chat page follow-up lost the conversation. Tests don't collide because every conversation gets a fresh UUID v7.
- CSRF: `symfony/security-csrf` isn't installed, so forms have no CSRF token (same as the moderation page). The "new conversation" form is a plain POST.
