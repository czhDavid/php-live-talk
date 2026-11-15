# 02: Customer context: memory and purchase history

**What to build:** The assistant knows who it's talking to. A developer runs `app:shop:chat <customer> "Pick me a new t-shirt"`. The agent starts with that demo customer's profile (sizes, fit) and style preferences loaded through a Symfony AI memory provider. It can also call a `purchase_history` tool that returns only that customer's past purchases, including returns and their reasons. Recommendations now use the right size, avoid colors the customer already owns, and avoid repeating a return. See the spec at `.scratch/shopping-assistant/spec.md`, especially the "Caller context for tools" gap and the demo story in Further Notes.

**Blocked by:** 01 (Tracer bullet)

**Status:** resolved

- [x] A customer repository (interface plus hard-coded implementation) holds 3 demo customers with an id, display name, size, fit preference and free-text style preferences, designed around the spec's three demo stories (v-neck fan with a "too tight" return; crew-neck buyer who owns the dark colors and whose obvious next pick is sold out in their size; new customer with no history).
- [x] A purchase history repository (interface plus hard-coded implementation) holds past purchases per customer: variant, date, price, and whether it was kept or returned with a reason. The new customer has none.
- [x] **Caller context gap:** a request-scoped `CurrentCustomer` holder (reset between requests via `ResetInterface`) is set by `ShoppingAssistant` before the agent call. It is marked as filling a Symfony AI gap. First check whether Symfony AI can pass caller context to tools and memory providers, and if it can, use that instead and update the spec's gaps table.
- [x] A `purchase_history` tool (`#[AsTool]`, no arguments) returns the current customer's purchases. The customer id is never a model-supplied argument.
- [x] A memory provider implementing Symfony AI's `MemoryProviderInterface` returns the current customer's profile and preferences, and is wired through the agent's `memory:` option in `ai.yaml`.
- [x] The system prompt is updated: use purchase history to infer size, avoid duplicates and repeated returns, and never reveal other customers' data.
- [x] `ShoppingAssistant` and `app:shop:chat` take a demo customer id. An unknown id throws a domain exception, and the command reports it cleanly.
- [x] Tests through `ShoppingAssistant` with scripted mocks cover: the request sent to the model contains the current customer's memory; `purchase_history` returns only the current customer's purchases, and a second call for another customer returns that customer's; the new customer gets an empty history; an unknown customer throws.
- [x] The configuration test now expects three tools and a memory provider.

## Comments

- Resolved. Demo customers `maya` (M, regular, v-neck fan; kept navy and grey v-necks, returned a white crew neck as "too tight across the chest and shoulders"), `tom` (L, regular, crew necks only; owns navy, black and grey crew necks, and green crew neck is sold out in L) and `nina` (S, slim, bright colors, no history). For maya the green v-neck is sold out in M, so her untried colors in stock are black and white.
- Caller context, verified against `vendor/symfony/ai-agent` 1.0.0-BETA1: a memory provider gets the `Input` (model, message bag with metadata, options), so memory *could* read a customer id from message metadata, but a tool only ever gets its `ToolCall` (`ToolboxInterface::execute(ToolCall)`, no input, options or bag; `AgentAwareInterface` only hands over the agent). The gap stands, so `CurrentCustomer` is the single source for both the tool and the memory provider (two sources could disagree). Spec gaps table updated.
- Memory: `memory: { service: App\Shopping\Customer\CustomerMemoryProvider }` registers a `MemoryInputProcessor` (priority -40, after the system prompt processor at -30). It rewrites the system message as `# Conversation Memory` + fixed framing text + memory + `# System Prompt` + the prompt file, so the prompt no longer starts with `AGENT_ID:` (ScriptedModel matches it anywhere, so that's fine).
- `ShoppingAssistant::chat(string $customerId, string $message)`; an unknown id throws `App\Shopping\Customer\UnknownCustomerException` before any model call; `app:shop:chat <customer> <message>` reports it with exit code 1.

