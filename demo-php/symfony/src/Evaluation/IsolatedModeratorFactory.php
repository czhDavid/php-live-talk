<?php

declare(strict_types=1);

namespace App\Evaluation;

use App\Moderation\EmptyReviewShortcut;
use App\Moderation\FinalPass;
use App\Moderation\Guardrail\Guardrail;
use App\Moderation\HumanReview\InMemoryPendingReviewIndex;
use App\Moderation\ReviewModerator;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Builds a ReviewModerator with the same agents as the real one, but with Symfony AI's
 * InMemoryMessageStore and an InMemoryPendingReviewIndex, so an evaluation run never creates
 * real pending reviews. Each call returns a fresh, empty pair.
 */
final readonly class IsolatedModeratorFactory
{
    /**
     * @param ServiceLocator<AgentInterface> $agents
     */
    public function __construct(
        #[AutowireLocator('ai.agent', indexAttribute: 'name')]
        private ServiceLocator $agents,
        private Guardrail $guardrail,
        private EmptyReviewShortcut $emptyReviewShortcut,
        private FinalPass $finalPass,
        private LockFactory $locks,
        #[Target('review_moderation')]
        private WorkflowInterface $workflow,
        private EventDispatcherInterface $events,
    ) {
    }

    public function create(): ReviewModerator
    {
        return new ReviewModerator(
            $this->agents,
            $this->guardrail,
            $this->emptyReviewShortcut,
            $this->finalPass,
            new InMemoryMessageStore(),
            new InMemoryPendingReviewIndex(),
            $this->locks,
            $this->workflow,
            $this->events,
        );
    }
}
