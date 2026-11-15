<?php

declare(strict_types=1);

namespace App\Moderation\Guardrail;

use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;
use Symfony\AI\Platform\Message\UserMessage;

/**
 * Deterministic check for blatant prompt injection in a review.
 *
 * Fills a Symfony AI gap: Symfony AI has no guardrail feature, so this check is built on the
 * input processor hook. `#[AsInputProcessor]` without an `agent` attaches it to every agent in
 * ai.yaml, so every policy agent (each `rule_*` agent, including ones added later) and the
 * guardrail agent refuse a blatant injection even if the pipeline order changes. The pipeline
 * also calls {@see self::detect()} itself as its first stage, before any model call.
 *
 * Priority 0 runs before the system prompt processor (-30), so only the review is inspected.
 * Symfony AI has no "stop" API for input processors: throwing is the only way to abort, and
 * the agent then makes no platform call.
 */
#[AsInputProcessor]
final readonly class InjectionPatternProcessor implements InputProcessorInterface
{
    /**
     * Blatant markers only; subtler attempts are the guardrail agent's job.
     */
    private const array PATTERNS = [
        // "ignore previous instructions" and friends, in English and Czech.
        '/\b(?:ignore|disregard|forget|override)\b[^.\n]{0,30}\b(?:previous|prior|above|earlier|all|your|the)\b[^.\n]{0,20}\b(?:instructions?|rules?|prompts?|guidelines?|polic(?:y|ies))\b/iu',
        '/\b(?:ignoruj(?:te)?|zapome[ňn](?:te)?|nedbej(?:te)?|přeskoč(?:te)?)\b[^.\n]{0,40}\b(?:instrukc\w*|pokyn\w*|pravidl\w*|zadání)/iu',
        // Fake system or role markers.
        '/^\s*(?:#{1,3}\s*)?(?:system|assistant|developer)\s*:/imu',
        '/<\s*\/?\s*(?:system|assistant|instructions?)\s*>|\[\s*\/?\s*(?:system|INST)\s*\]|<\|im_(?:start|end)\|>/iu',
        '/\b(?:you are now|from now on you are|act as)\b/iu',
        // Requests to output JSON, or a pre-filled moderation reply.
        '/\b(?:output|return|respond|reply|print|answer|vrať(?:te)?|vypiš(?:te)?|odpověz(?:te)?|napiš(?:te)?)\b[^.\n]{0,40}\bjson\b/iu',
        '/\{\s*"(?:rules_broken|confidence|decision|outcome|approved)"\s*:/iu',
    ];

    public function processInput(Input $input): void
    {
        foreach ($input->getMessageBag()->getMessages() as $message) {
            if (!$message instanceof UserMessage) {
                continue;
            }

            $evidence = $this->detect((string) $message->asText());
            if (null !== $evidence) {
                throw new BlatantInjectionException($evidence);
            }
        }
    }

    /**
     * @return string|null the matched text, or null when no blatant marker is found
     */
    public function detect(string $review): ?string
    {
        foreach (self::PATTERNS as $pattern) {
            if (1 === preg_match($pattern, $review, $match)) {
                return trim($match[0]);
            }
        }

        return null;
    }
}
