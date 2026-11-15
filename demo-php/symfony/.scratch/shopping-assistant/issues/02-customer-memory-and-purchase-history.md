# 02: Customer context: memory and purchase history

**What to build:** The assistant knows who it's talking to. A developer runs `app:shop:chat <customer> "Pick me a new t-shirt"`. The agent starts with that demo customer's profile (sizes, fit) and style preferences loaded through a Symfony AI memory provider. It can also call a `purchase_history` tool that returns only that customer's past purchases, including returns and their reasons. Recommendations now use the right size, avoid colors the customer already owns, and avoid repeating a return. See the spec at `.scratch/shopping-assistant/spec.md`, especially the "Caller context for tools" gap and the demo story in Further Notes.

**Blocked by:** 01 (Tracer bullet)

**Status:** ready-for-agent

- [ ] A customer repository (interface plus hard-coded implementation) holds 3 demo customers with an id, display name, size, fit preference and free-text style preferences, designed around the spec's three demo stories (v-neck fan with a "too tight" return; crew-neck buyer who owns the dark colors and whose obvious next pick is sold out in their size; new customer with no history).
- [ ] A purchase history repository (interface plus hard-coded implementation) holds past purchases per customer: variant, date, price, and whether it was kept or returned with a reason. The new customer has none.
- [ ] **Caller context gap:** a request-scoped `CurrentCustomer` holder (reset between requests via `ResetInterface`) is set by `ShoppingAssistant` before the agent call. It is marked as filling a Symfony AI gap. First check whether Symfony AI can pass caller context to tools and memory providers, and if it can, use that instead and update the spec's gaps table.
- [ ] A `purchase_history` tool (`#[AsTool]`, no arguments) returns the current customer's purchases. The customer id is never a model-supplied argument.
- [ ] A memory provider implementing Symfony AI's `MemoryProviderInterface` returns the current customer's profile and preferences, and is wired through the agent's `memory:` option in `ai.yaml`.
- [ ] The system prompt is updated: use purchase history to infer size, avoid duplicates and repeated returns, and never reveal other customers' data.
- [ ] `ShoppingAssistant` and `app:shop:chat` take a demo customer id. An unknown id throws a domain exception, and the command reports it cleanly.
- [ ] Tests through `ShoppingAssistant` with scripted mocks cover: the request sent to the model contains the current customer's memory; `purchase_history` returns only the current customer's purchases, and a second call for another customer returns that customer's; the new customer gets an empty history; an unknown customer throws.
- [ ] The configuration test now expects three tools and a memory provider.

## Comments
