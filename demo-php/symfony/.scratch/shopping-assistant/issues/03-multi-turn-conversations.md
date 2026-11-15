# 03: Multi-turn conversations

**What to build:** The shopper can follow up ("something brighter?", "do you have that in L?") and the assistant remembers the conversation. Each chat turn returns a conversation id. Passing it back continues the same conversation, which Symfony AI keeps through the agent's `message_store:` option on a cache-backed store (no Doctrine). From the console, `app:shop:chat --conversation=<id> ...` continues a conversation and every run prints the id to continue with. See the spec at `.scratch/shopping-assistant/spec.md`.

**Blocked by:** 01 (Tracer bullet)

**Status:** resolved

- [x] A cache-backed message store for shopping conversations is configured in `ai.yaml` (cache message store bridge, already installed) with a sensible TTL, and set as the `shopping_assistant` agent's `message_store`.
- [x] `ShoppingAssistant` takes an optional conversation id: none starts a new conversation, and an id continues it (the message bag carries that id). The chat turn includes the conversation id.
- [x] Each chat turn's tool trace contains only the tool calls from that turn, not earlier ones loaded from the store.
- [x] `app:shop:chat` has a `--conversation` option and prints the conversation id after the reply.
- [x] Tests through `ShoppingAssistant` with scripted mocks cover: a second turn with the same id sends the earlier user and assistant messages to the model; a turn without an id starts empty; two different ids don't share history. Tests use an in-memory or array-cache store.
- [x] The configuration test checks that the agent has a message store.

## Comments

- Resolved: `shopping_conversations` cache message store in `ai.yaml` (Symfony AI cache bridge, `cache.shopping_conversations` filesystem pool, `ttl: 7200` renewed on every save; `cache.adapter.array` in the test env), set as the `shopping_assistant` agent's `message_store`. The conversation id is the message bag id (UUID v7, the store's key): `ShoppingAssistant::chat($message, ?$conversationId)` builds `new MessageBag(...)` without an id and `MessageBag::forId(...)` with one; `ChatTurn::$conversationId` carries it. A malformed id (not a UUID v7) throws `ShoppingAssistantException`. The tool trace still matches by the turn's user message id, so stored turns are excluded (tested). `app:shop:chat --conversation=<id>` continues a conversation and prints `Conversation: <id>`. Not a Symfony AI gap. Note for 04: with two message stores the bundle no longer aliases plain `MessageStoreInterface`; use `#[Target('shopping_conversations')]` to load a stored conversation.
