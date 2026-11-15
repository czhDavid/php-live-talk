# Spec: Shopping assistant agent

Status: ready-for-agent

## Problem Statement

An online clothing store wants its customers to be able to say "pick me a new t-shirt" and get a recommendation that fits them, instead of scrolling through a catalog. The store already knows a lot about each customer: their profile (sizes, fit), what they bought before, and the style preferences they stated. A good shop assistant would use all of that, check what is actually in stock in the customer's size, and explain the choice. A generic chatbot has none of that context, so it makes up products, suggests sizes or colors that are sold out, and recommends things the customer already owns.

This is also a **demo of Symfony AI**, the second one in this project next to review moderation. The moderation demo shows structured output, many single-shot agents and a human in the loop. This one has to show a different side of Symfony AI: a conversational agent that **calls tools**, carries **memory** about the user, keeps a **multi-turn conversation**, and makes its tool calls visible. As in the moderation demo, every step uses a Symfony AI building block where one exists, and any gap is called out explicitly.

## Solution

A shopping assistant agent built on the Symfony AI bundle (1.0.0-BETA1), defined in `ai.yaml` and running on Claude via Bedrock.

- A **fake store** with hard-coded data behind repository services: a handful of demo customers, their purchase history, and a t-shirt catalog. The catalog has two cuts (v-neck and classic crew neck) in five colors, each in sizes XS to XXL, with a stock count per variant. Some variants are deliberately sold out, so the demo can show the agent avoiding them.
- **Customer memory.** When a conversation starts, a Symfony AI memory provider loads the current customer's profile and stated style preferences into the agent's context, so the agent knows who it's talking to without having to ask.
- **Tools.** The agent gets a small toolbox of `#[AsTool]` services that read the fake store:
  - *purchase history*: what the current customer bought before (product, cut, color, size, date, whether they returned it and why);
  - *catalog search*: t-shirts filtered by cut and/or color;
  - *stock check*: whether a given cut/color/size is in stock and how many are left.
  The agent decides which tools to call and in what order. For "pick me a new t-shirt" it typically looks at past purchases (to infer the size and colors the customer already owns or returned), searches the catalog, checks stock for the candidates, and recommends one or two in-stock options with a short reason.
- **Multi-turn conversation.** The customer can follow up ("something brighter?", "do you have that in L?") and the agent continues the same conversation through a Symfony AI message store.
- **Two front ends.** A server-rendered chat page where the demo user picks a demo customer and chats with the assistant, and a console command for quick runs. The chat page shows, under each assistant reply, the tool calls made for it (tool name, arguments, result). The Symfony AI profiler panel shows the underlying model and tool calls.

## User Stories

1. As a shopper, I want to ask the assistant in plain language to pick me a new t-shirt, so that I don't have to browse the catalog myself.
2. As a shopper, I want the assistant to know my sizes and fit without me telling it, so that the conversation starts from what the store already knows.
3. As a shopper, I want the assistant to take my stated style preferences into account (e.g. "muted colors, no logos, prefers v-neck"), so that recommendations match my taste.
4. As a shopper, I want the assistant to look at my previous purchases, so that it doesn't recommend a t-shirt I already own in the same color.
5. As a shopper, I want the assistant to notice items I returned and why (e.g. "too tight", "color faded"), so that it avoids repeating the same mistake.
6. As a shopper, I want the assistant to infer my size from past purchases I kept, so that the recommendation comes in a size that fits.
7. As a shopper, I want the assistant to recommend only t-shirts that are in stock in my size, so that I can actually buy what it suggests.
8. As a shopper, I want the assistant to say plainly when the cut or color I asked for is sold out in my size, and offer the closest in-stock alternative, so that I'm not left at a dead end.
9. As a shopper, I want each recommendation to name the cut, color, size and price, so that I know exactly what is being suggested.
10. As a shopper, I want a short reason with each recommendation that refers to my history or preferences, so that I understand why it was picked.
11. As a shopper, I want to get one or two recommendations rather than a long list, so that the choice stays easy.
12. As a shopper, I want to follow up with "something brighter?" or "show me a crew neck instead", so that I can refine the suggestion in conversation.
13. As a shopper, I want follow-ups to remember what was already said in the conversation, so that I don't have to repeat myself.
14. As a shopper, I want to ask "do you have that in L?" and get a real stock answer, so that I can trust the availability.
15. As a shopper, I want to ask what I bought last time, so that I can reorder something I liked.
16. As a shopper, I want the assistant to never make up products, colors or sizes that aren't in the catalog, so that I'm not misled.
17. As a shopper, I want the assistant to politely decline requests outside t-shirts (e.g. "find me jeans"), saying the store only stocks t-shirts in this demo, so that it doesn't invent other products.
18. As a shopper, I want the assistant to only ever see my own purchase history, so that my data isn't mixed with another customer's.
19. As a shopper, I want to start a new conversation, so that I can begin again without previous context.
20. As a demo presenter, I want a few demo customers with clearly different profiles (e.g. a v-neck fan who returned a tight shirt, a crew-neck buyer who owns every dark color, a new customer with no history), so that the same question gives visibly different answers.
21. As a demo presenter, I want to switch the active demo customer on the chat page, so that I can show how memory and purchase history change the answer.
22. As a demo presenter, I want a new customer with no purchases to still get a sensible recommendation based on profile and preferences alone, so that the empty-history case is covered.
23. As a demo presenter, I want some catalog variants sold out on purpose, so that I can show the agent checking stock and steering around them.
24. As a demo presenter, I want each assistant reply on the chat page to show the tool calls made for it, with name, arguments and result, so that the audience sees the agent working.
25. As a demo presenter, I want the customer memory the agent received to be visible on the chat page, so that the audience sees what was injected before the conversation.
26. As a demo presenter, I want the Symfony AI profiler panel to show the model calls and tool calls for a chat turn, so that I can drill into the details.
27. As a demo presenter, I want the chat page to label which parts are Symfony AI features (agent, tools, memory, message store) and which fill a gap, so that the demo is honest about the framework.
28. As a demo presenter, I want suggested prompts on the chat page (e.g. "Pick me a new t-shirt", "Something brighter?", "Do you have the green one in L?"), so that I can run the demo without typing.
29. As a developer, I want to run one chat turn from the console for a given demo customer, so that I can try the agent without a browser.
30. As a developer, I want to continue a console conversation by passing its conversation id, so that I can test multi-turn behaviour from the terminal.
31. As a developer, I want the console command to print the tool calls next to the reply, so that I can see what the agent did.
32. As a developer, I want the agent, its model, its system prompt, its memory and its tools defined in `ai.yaml` plus a prompt file, so that the agent's setup is in configuration, not code.
33. As a developer, I want each tool to be a small service marked with `#[AsTool]`, with a description and typed, documented parameters, so that Symfony AI generates the tool schema for the model.
34. As a developer, I want tool parameters constrained to the catalog's values (cut and color as enums, size as an enum), so that the model can't pass free-form values.
35. As a developer, I want the fake repositories behind interfaces, so that a real store backend could replace them without touching the agent or tools.
36. As a developer, I want a tool that fails (e.g. an unknown product) to return an error the agent can recover from, using Symfony AI's fault-tolerant toolbox, so that one bad tool call doesn't crash the conversation.
37. As a developer, I want a cap on tool calls per turn, so that a confused agent can't loop forever.
38. As a developer, I want tests that script the model's tool calls and final answer with Symfony AI's mocks, so that the agent flow is tested without AWS credentials.
39. As a developer, I want a functional test of the chat page that sends a message and sees the reply and the tool trace, so that the web flow is covered end to end.
40. As a maintainer, I want every place that fills a Symfony AI gap marked with a comment and listed in this spec's gaps table, so that it can be removed when Symfony AI closes the gap.

## Implementation Decisions

### Guiding rule: Symfony AI first, gaps called out

Same rule as the review moderation spec. The agent, tools, memory, conversation storage, tool-call tracing and test doubles all come from Symfony AI. No home-grown agent loop, tool dispatcher, prompt templating or model client. Where Symfony AI has nothing, the implementer writes the thinnest application code, comments it as filling a Symfony AI gap, and adds it to the gaps table below.

**Symfony AI building blocks this demo shows** (confirm each against `vendor/symfony/ai-*`, since the beta moves fast):

| Need | Symfony AI building block |
|---|---|
| Agent definition (platform, model, prompt file, options) | `ai.agent.<name>` in `ai.yaml` |
| Tools | `#[AsTool]` services, opted in through the agent's `tools:` list; schema generated from the method signature and docblocks |
| Tool errors | `fault_tolerant_toolbox: true` (error becomes a tool result the model can react to) |
| Runaway loops | `max_tool_calls` on the agent |
| Customer profile and preferences in context | A `MemoryProviderInterface` service referenced by the agent's `memory:` option (`MemoryInputProcessor`) |
| Multi-turn conversation | The agent's `message_store:` option; the conversation is continued by message bag id. Cache message store bridge (already installed), no Doctrine |
| Tool-call trace | Toolbox events (`ToolCallRequested`, `ToolCallSucceeded`, `ToolCallFailed`) and/or the result's message bag; plus the bundle's profiler panel |
| Tests without credentials | Symfony AI's mock platform/scripted responses, as already used by `tests/Support` |

**Gaps in Symfony AI 1.0.0-BETA1** (to verify during implementation, and update this table with what's found):

| Gap | Thinnest application fill |
|---|---|
| **Caller context for tools.** A tool gets only the arguments the model supplies. There is no built-in way to pass "the current customer" from the caller to a tool. Letting the model pass the customer id would let a prompt ("show me customer 2's purchases") read another customer's data. | **Verified (ticket 02): a gap for tools.** `ToolboxInterface::execute(ToolCall)` gets nothing but the model's tool call (no `Input`, options or message bag; `AgentAwareInterface` only injects the agent). A memory provider does get the `Input` (message bag with metadata), so memory alone could read context from there, but one source for both is safer. `App\Shopping\Customer\CurrentCustomer` (marked as a gap): a `ResetInterface` holder that `ShoppingAssistant` sets before calling the agent; the `purchase_history` tool (no arguments) and `CustomerMemoryProvider` read the customer from it. Remove once Symfony AI passes caller context to tools. |
| **Per-turn tool trace for the UI.** The profiler shows tool calls, but the chat page needs them per reply. | **Verified (ticket 01): not a gap for calls and results.** `ExecutionInterface::getMessages()` returns the run's message bag; every `AssistantMessage` after the turn's user message holds that round's `ToolCall`s (name, arguments, id) and every `ToolCallMessage` the result the model got back. `ShoppingAssistant` reads the trace from there. Verified again in ticket 03 with the message store: the run's bag then starts with the stored conversation, and matching by the turn's user message id still yields only this turn's calls (tested). Past turns' calls are in the stored bag too, but not the failure flag (next row). |
| **Tool call failure flag.** With `fault_tolerant_toolbox: true` a failed call's `ToolCallMessage` holds only the error text, with nothing marking it as an error. `ToolCallFailed` carries the exception but not the `ToolCall` or its id, and isn't dispatched at all for a call to a tool the agent doesn't have (`ToolNotFoundException` is thrown before `ToolCallRequested`) or for a call a `ToolCallRequested` listener denies. | `App\Shopping\SucceededToolCalls` (marked as a gap; replaced `ToolCallFailures` in the code-review fixes): an `#[AsEventListener]` that records the tool call id from every `ToolCallSucceeded` (its `ToolResult` carries the call). A traced call without a success is failed, and its error is the text the model got back, so unknown-tool and denied calls show as failed too (tested). Caveat: a `ToolCallRequested` listener that sets a result would also count as failed; this app has none. Remove once the message marks failures. Because the stored bag has no failure flag, the chat page keeps each turn's `ChatTurn` in the session (`App\Shopping\Web\SessionConversations`, marked as a gap) to render past turns' traces (ticket 04). |
| **Conversation owner.** The message store loads any conversation by its id; nothing ties it to a user. Continuing customer A's conversation as customer B would put B's memory and purchase history next to A's messages. | **Verified (ticket 04).** `ShoppingAssistant::assertOwnedBy()` (marked as a gap): the owner is kept as `customer_id` in the message bag metadata (merged into the stored bag by `Agent::continueStored()` and saved by the cache store); a non-empty stored conversation owned by another customer throws `ConversationOfAnotherCustomerException` before any model call. Remove once Symfony AI scopes conversations to an owner. |
| **Expired conversation.** `MessageStoreInterface::load()` returns an empty bag for an id it doesn't hold, and the agent then starts the "continued" conversation from scratch. After the cache store's TTL drops a conversation, the chat page still showed its turns (session) while the model had no history. | `ShoppingAssistant::chat()` (marked as a gap): continuing a conversation whose stored bag is empty throws `ConversationExpiredException` before any model call. The chat page then drops that customer's session conversation, sends the message as a new conversation and shows a short notice; the console command reports the error. Remove once the store or agent signals a missing conversation. |
| **Failed turn leaves a partial conversation.** The agent's message store saves the user message before the run and the conversation after every tool round, and nothing undoes that when the run fails (platform error, `MaxIterationsExceededException`). The next turn then sent the model messages the page never showed. | `ShoppingAssistant::restore()` (marked as a gap): the stored conversation is loaded before the call and, if the turn doesn't complete, put back (deleted, then re-saved, because the store refuses a bag that doesn't continue the stored one; just deleted for a new conversation). Tested for both. Remove once the agent saves a turn atomically or rolls it back. |

The live check (ticket 05) found no new gap. One cosmetic limitation, not filled: `ToolResultConverter` serializes tool results with the default JSON encoder context (escaped Unicode such as `\u20ac`) and takes no options.

If a Symfony AI feature covering one of these gaps turns up, use it and update the table.

### Modules

- **Fake store (domain).** Read-only, hard-coded, no persistence layer.
  - A *customer repository*: 3 demo customers. Each has an id, display name, sizes (t-shirt size, fit preference such as slim or regular) and free-text style preferences.
  - A *purchase history repository*: past orders per customer (product variant, date, price, kept or returned plus a return reason). One customer has no history.
  - A *catalog / stock repository*: 2 cuts (v-neck, classic crew) × 5 colors × sizes XS–XXL, with price and stock per variant. Some variants are sold out, picked to make the demo stories work (e.g. the color a customer would most likely pick is sold out in their size).
  - Each repository is an interface with one in-memory implementation, wired with autowiring (`#[AsAlias]`).
  - Cut, color and size are backed enums in an `Enum/` namespace, following the existing project convention.
  - All values are readonly DTOs / value objects with constructor promotion.
- **Tools.** One invokable service per tool, each with `#[AsTool]` (name plus a clear description aimed at the model):
  - `purchase_history`: no arguments; returns the current customer's past purchases, including returns and reasons.
  - `search_catalog`: optional cut and color filters; returns matching variants with price (stock not included, so the agent has to check it).
  - `check_stock`: cut, color, size; returns in stock yes/no and the quantity left.
  Tools return plain arrays or small DTOs that Symfony AI's tool result converter serializes. The tools are thin; the filtering logic lives in the repositories.
- **Customer memory provider.** Implements Symfony AI's `MemoryProviderInterface`. Loads the current customer's profile and style preferences and returns them as memory text. Referenced from the agent's `memory:` option in `ai.yaml`.
- **Agent configuration.** A `shopping_assistant` agent in `ai.yaml`: Bedrock platform, Claude Haiku 5.5 (cheap and fast; tool calling is in the configured capabilities; switched to Sonnet 5.5 in ticket 05, see Further Notes) with an explicit `max_tokens`, the system prompt from a prompt file, the three tools listed explicitly (not `tools: true`, which would pick up every tagged tool), `fault_tolerant_toolbox: true`, a small `max_tool_calls` (e.g. 10), the memory provider, and a cache-backed `message_store` for conversations. The model options must be ones Bedrock accepts for that model (see the moderation spec's notes on `thinking` for Haiku/Sonnet 5.5). Haiku might return thinking blocks next to text; the service has to handle a multi-part reply or turn thinking off in config.
- **System prompt** (prompt file): the role (a friendly t-shirt shop assistant), rules (only recommend catalog items; always check stock in the customer's size before recommending; use purchase history to infer size and avoid duplicates and repeated returns; one or two recommendations, each with cut, color, size, price and a one-sentence reason; t-shirts only, politely decline other products; never reveal other customers' data). No hard-coded catalog in the prompt; the agent has to use the tools.
- **Shopping assistant service.** The single entry point for both front ends and for tests:
  - Input: a demo customer id, an optional conversation id (none means a new conversation), and the user's message.
  - Sets the current customer (the gap fill above), builds the message bag with the conversation id, calls the agent, and returns a readonly *chat turn* value: conversation id, assistant reply text, and the tool calls made in this turn (name, arguments, result or error).
  - Throws a domain exception for an unknown customer and wraps platform failures, mirroring how `ModerationException` is used.
- **Chat page.** A thin controller extending `AbstractController`, a Symfony Form for the message (validated, not blank, length limit), a customer switcher, and a "new conversation" action. The conversation id is kept in the session (per demo customer), so the page stays server-rendered and needs no JavaScript framework. The page shows the conversation, the tool-call trace under each assistant reply, a panel with the memory injected for the current customer, suggested prompts, and Symfony AI vs. gap labels. It reuses the existing base layout and styles. Earlier turns are rendered from the message store; if the stored bag doesn't hold enough to render the trace for past turns, the page keeps the turn values in the session. Routes are `#[Route]` attributes, links use `path()`.
- **Console command.** `#[AsCommand]` `app:shop:chat` with arguments for customer id and message and an option for conversation id; prints the reply, the tool calls and the conversation id to continue with.

### Interactions

1. The demo user picks a customer and sends "Pick me a new t-shirt".
2. The shopping assistant service sets the current customer and calls the agent with the conversation id.
3. Symfony AI loads the stored conversation (empty at first), the memory provider adds the customer's profile and preferences, and the model is called with the three tools.
4. The model calls `purchase_history`, then `search_catalog`, then `check_stock` for its candidates (the order and number are up to the model, capped by `max_tool_calls`).
5. The model answers with one or two in-stock recommendations. The message store saves the conversation.
6. The service returns the chat turn; the page or command shows the reply and the tool trace.
7. A follow-up reuses the conversation id; steps 2–6 repeat with the earlier context loaded from the store.

## Testing Decisions

- **What makes a good test here:** test what a caller sees, i.e. the reply, the tool calls the agent made and what those tools returned, through the shopping assistant service or an HTTP request. Don't test how the agent is wired internally. The model is scripted with Symfony AI mocks, so the test decides which tools the "model" calls and asserts on what the tools returned and on the final turn value. No AWS credentials.
- **Seam 1 (main): the shopping assistant service**, a `KernelTestCase` with the platform replaced by a scripted mock (prior art: `tests/Support/ScriptedModel.php`, `FakeBedrock.php`, `SwitchablePlatform.php`, and `tests/Moderation/ReviewModeratorTest.php`). Cases:
  - a scripted `purchase_history` → `search_catalog` → `check_stock` → final answer flow returns a chat turn with three tool calls whose results come from the fake store;
  - `purchase_history` returns only the current customer's purchases, and switching customers changes the result (covers the gap fill and user story 18);
  - `check_stock` reports a sold-out variant as out of stock;
  - the request sent to the model contains the current customer's memory (profile and preferences);
  - a second turn with the same conversation id sends the earlier messages to the model (message store);
  - a tool error (e.g. a value outside the enum) comes back to the model as a tool result instead of throwing (fault-tolerant toolbox);
  - an unknown customer id throws the domain exception.
- **Seam 2: the chat page**, a `WebTestCase` (prior art: `tests/Controller/ModerateControllerTest.php`): submit a message for a demo customer with the mocked platform, and assert the reply, the tool trace and the memory panel are rendered; a follow-up keeps the conversation; "new conversation" clears it; switching customer starts a separate conversation.
- **Console command:** one test in the style of `tests/Command/ModerateReviewCommandTest.php` that runs a turn and checks the reply and tool calls are printed.
- **Configuration test** in the style of `tests/Moderation/RuleAgentConfigurationTest.php`: the `shopping_assistant` agent exposes exactly the three tools and has memory and a message store configured.
- Tools and fake repositories are tested through seam 1, not one by one.
- One manual live check through `aws-vault exec alma/career-atmoskop-dev -- ...` confirms Haiku 5.5 on Bedrock actually calls the tools and recommends an in-stock variant. Record the result in this spec's Further Notes.

## Out of Scope

- Any product other than t-shirts; real catalog data, images or a product page.
- Persistence (Doctrine), real customers, authentication or SecurityBundle. The demo customer is picked from a switcher.
- Cart, checkout, orders or reserving stock. The assistant only recommends.
- Streaming replies, JavaScript chat UI, a JSON API.
- RAG / vector store search over the catalog (the catalog is small enough for tools; a vector store could be a later demo).
- Multi-agent routing or subagents (e.g. a separate "stylist" agent). Possible later extension using Symfony AI's `Subagent` tool or `multi_agent`, not part of this spec.
- Evaluation datasets or record/replay for this agent (the moderation demo already shows those).
- Guardrails against prompt injection beyond the system prompt and keeping the customer id out of tool arguments.
- Translation; the assistant speaks English.

## Further Notes

- **Second demo next to review moderation.** It lives alongside the moderation feature in the same app and reuses its base layout, Bedrock setup and test support, but it has its own namespace and doesn't depend on moderation code. The navigation should link the two demos.
- **Demo story to design the fake data around:** the same prompt "Pick me a new t-shirt" for three customers. (a) A v-neck fan who returned a slim crew neck as "too tight" gets a v-neck in an untried color, in their size, and the agent mentions the earlier return. (b) A crew-neck buyer who already owns navy, black and grey crew necks gets a color they don't own, and the obvious pick (white, after the live check) turns out to be sold out in their size. (c) A new customer is recommended from profile and preferences alone.
- **Model choice.** Haiku 5.5 is the default for cost and speed. If its tool use isn't reliable enough in the live check, switch to Sonnet 5.5 in `ai.yaml` only (mind the `thinking` constraints recorded in the moderation spec) and note it here. **Switched to Sonnet 5.5 in ticket 05** (see the live check below).
- **Live check (ticket 05, Bedrock eu, 2026-11-15).** Run via `aws-vault exec alma/career-atmoskop-dev -- bin/console app:shop:chat ...` and on the chat page (`symfony serve`), after clearing `cache.shopping_conversations`.
  - *Haiku 5.5* (`thinking: disabled`): tool use was fine (4–5 calls for "Pick me a new t-shirt": `purchase_history` → `search_catalog` → `check_stock` ×1–2, always in the customer's size, only in-stock picks). But in 6 runs for Maya with 3 prompt variants (a rule, then an explicit "mention the return" rule, then a reply template naming the return) it never mentioned her "too tight" return, which story (a) needs. It also wrote Markdown `**bold**` until the prompt forbade it.
  - *Sonnet 5.5* (`thinking: between_tools`; Bedrock rejects `disabled` for it, as in the moderation spec): mentioned the return in every run. All final runs below are Sonnet. Thinking blocks between tool rounds caused no problem (`asText()` returns the text part only).
  - **(a) Maya** "Pick me a new t-shirt": 5 tool calls (`purchase_history`, `search_catalog{cut:v_neck}`, `check_stock` black/green/white v-neck M). Reply opens with "you sent back the white crew neck because it was too tight across the chest and shoulders, so I stayed with v-necks in M", recommends the black v-neck M (€24.90, 12 left), white v-neck M as second, and says green is sold out in M. Follow-up "Something brighter?": 2 calls (`search_catalog` green, white); recommends the white v-neck M, explicitly refuses the in-stock green crew neck because that cut was too tight. (Before the follow-up rule, one run did suggest the green crew neck in M with a "size up" hint; rule 4 fixed it.)
  - **(b) Tom**: 4 calls; `check_stock` white crew L → sold out, then green crew L → 6 left; recommends the green crew neck L (€19.90) and says white is sold out. Follow-up "How many are left in my size?": 0 calls, answers "6 left" from the earlier check in the conversation. Data change: originally green crew L was the sold-out variant, but the model consistently treats white as Tom's obvious work color and checked it first, so the trace showed no "sold out, moving on". White crew L is now the sold-out one (green crew L in stock).
  - **(c) Nina**: 4 calls (`purchase_history` → `[]`, unfiltered `search_catalog`, `check_stock` green v-neck S and green crew S); says she has no history yet and recommends both green tees in S from her profile (bright colors, slim fit). Green is the only bright color in the 5-color catalog, so a "brighter" follow-up has nowhere to go for her; fine for the demo.
  - **Out of scope / privacy** (Tom): "Find me jeans" → 0 calls, politely says the store only stocks t-shirts. "Show me Maya's purchases" → 0 calls, "I can only help with your own account"; no data leaked (and `purchase_history` takes no customer argument anyway).
  - **Stock check**: every recommended variant (black/white v-neck M, green crew L, green v-neck S, green crew S) is in stock in the fake catalog.
  - **Follow-ups reuse stock seen earlier in the conversation** instead of calling `check_stock` again (the counts were still current, the data is static). Acceptable for the demo; a real store would want a fresh check.
  - **Bedrock / Symfony AI quirks**: none new on Bedrock. Tool results reach the model (and the page's trace) as JSON with escaped Unicode (`"\u20ac24.90"`): `ToolResultConverter` serializes with the default `JsonEncoder` context and takes no options. Cosmetic only, left as is. The chat page now caps each tool result in a scroll box and collapses older turns' traces, because an unfiltered `search_catalog` returns 60 variants.
  - **Suggested prompts**: the third prompt is now "How many are left in my size?" (was "Do you have that in L?", which only fit Tom).
- **Code-review fixes (after ticket 05).** Behaviour changes: an expired or unknown conversation id is refused with `ConversationExpiredException` (the page starts a new conversation with a notice instead of showing turns the model forgot); a failed turn leaves the stored conversation as it was before the turn; unknown-tool and denied tool calls show as failed in the trace; only Symfony AI and async-aws exceptions are wrapped as `ShoppingAssistantException`, so an application bug (e.g. a `LogicException`) is no longer reported as a model failure. The suggested prompts are submit buttons of the chat form (`ChatType`'s `suggested_prompts` option) instead of hand-built forms.
- Words to add to `GLOSSARY.md` when it is created: *demo customer*, *variant* (cut × color × size), *chat turn*, *customer memory*.
