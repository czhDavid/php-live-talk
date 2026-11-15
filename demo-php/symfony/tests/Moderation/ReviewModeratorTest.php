<?php

declare(strict_types=1);

namespace App\Tests\Moderation;

use App\Moderation\Dto\BorderlineRule;
use App\Moderation\Dto\FinalPassReview;
use App\Moderation\Dto\PendingReview;
use App\Moderation\Dto\RuleFinding;
use App\Moderation\Dto\RuleViolation;
use App\Moderation\Dto\Verdict;
use App\Moderation\Enum\BorderlineResolution;
use App\Moderation\Enum\DecidedBy;
use App\Moderation\Enum\Decision;
use App\Moderation\Enum\EscalationReason;
use App\Moderation\Enum\FinalPassAgreement;
use App\Moderation\Enum\RuleOutcome;
use App\Moderation\ModerationException;
use App\Moderation\ReviewModerator;
use App\Tests\Support\ScriptedModel;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\TraceablePlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ReviewModeratorTest extends KernelTestCase
{
    protected function setUp(): void
    {
        // Each test scripts only the agents it is about; every other rule agent finds nothing
        // and the final pass agrees.
        self::getContainer()->get('cache.pending_reviews')->clear();
        $this->model()->replyClearForUnscriptedRules();
    }

    public function testACleanReviewTheFinalPassAgreesWithIsApprovedByTheAgents(): void
    {
        $this->model()->replyForAgent('final_pass', '{"agreement": "agree", "reason": "Nothing problematic across rules."}');

        $verdict = $this->verdictFor('Výplata vždy včas a kolektiv super.');

        self::assertSame(Decision::Approved, $verdict->decision);
        self::assertSame(DecidedBy::Agents, $verdict->decidedBy);
        $finalPass = $verdict->trace[array_key_last($verdict->trace)];
        self::assertSame('final_pass', $finalPass->stage);
        self::assertSame('agree', $finalPass->decision);
        self::assertEquals(new FinalPassReview(FinalPassAgreement::Agree, 'Nothing problematic across rules.'), $finalPass->output);
    }

    public function testACleanReviewIsApproved(): void
    {
        $this->model()->replyForRule('rule_7', '{"ruleId": "rule_7", "outcome": "clear", "evidence": "", "reason": "No salary figure."}');

        $verdict = $this->verdictFor('Ve firmě panuje přátelské prostředí a manažeři naslouchají návrhům na zlepšení.');

        self::assertSame(Decision::Approved, $verdict->decision);
        self::assertSame(DecidedBy::Agents, $verdict->decidedBy);
        self::assertSame([], $verdict->violations);
        self::assertSame([], $verdict->borderline);
    }

    public function testAConcreteSalaryFigureIsRejectedUnderRule7WithItsEvidence(): void
    {
        $this->model()->replyForRule('rule_7', '{"ruleId": "rule_7", "outcome": "violated", "evidence": "45 000 Kč", "reason": "Concrete salary figure."}');

        $verdict = $this->verdictFor('Nechápu, proč má pořád tak vysoký plat 45 000 Kč!');

        self::assertSame(Decision::Rejected, $verdict->decision);
        self::assertSame(DecidedBy::Agents, $verdict->decidedBy);
        self::assertEquals([new RuleViolation('rule_7', '45 000 Kč', 'Concrete salary figure.')], $verdict->violations);
    }

    public function testEachRuleCheckIsRecordedInTheModerationTraceWithItsTokenUsage(): void
    {
        $this->model()->replyForRule('rule_7', '{"ruleId": "rule_7", "outcome": "violated", "evidence": "45 000 Kč", "reason": "Concrete salary figure."}');

        $verdict = $this->verdictFor('Nechápu, proč má pořád tak vysoký plat 45 000 Kč!');

        self::assertSame(
            ['rule_1', 'rule_2', 'rule_3', 'rule_4', 'rule_5', 'rule_6', 'rule_7', 'rule_8', 'rule_9', 'rule_10', 'rule_11'],
            array_values(array_filter(array_map(static fn ($entry) => $entry->stage, $verdict->trace), static fn (string $stage): bool => str_starts_with($stage, 'rule_'))),
        );
        $entry = $verdict->trace[array_search('rule_7', array_map(static fn ($entry) => $entry->stage, $verdict->trace), true)];
        self::assertSame('rule_7', $entry->stage);
        self::assertSame('Nechápu, proč má pořád tak vysoký plat 45 000 Kč!', $entry->inputSummary);
        self::assertEquals(new RuleFinding('rule_7', RuleOutcome::Violated, '45 000 Kč', 'Concrete salary figure.'), $entry->output);
        self::assertSame('violated', $entry->decision);
        self::assertGreaterThanOrEqual(0.0, $entry->durationMs);
        self::assertSame(120, $entry->tokenUsage?->getPromptTokens());
        self::assertSame(30, $entry->tokenUsage->getCompletionTokens());
    }

    public function testANameAndASalaryFigureAreBothListedInRuleOrder(): void
    {
        // Scripted out of rule order on purpose: the verdict follows rule order, not reply order.
        $this->model()->replyForRule('rule_7', '{"ruleId": "rule_7", "outcome": "violated", "evidence": "45 000 Kč", "reason": "Concrete salary figure."}');
        $this->model()->replyForRule('rule_1', '{"ruleId": "rule_1", "outcome": "violated", "evidence": "ředitel Novák", "reason": "Names a specific person."}');

        $verdict = $this->verdictFor('Tenhle ředitel Novák je hrozný. Nechápu, proč má pořád tak vysoký plat 45 000 Kč!');

        self::assertSame(Decision::Rejected, $verdict->decision);
        self::assertEquals([
            new RuleViolation('rule_1', 'ředitel Novák', 'Names a specific person.'),
            new RuleViolation('rule_7', '45 000 Kč', 'Concrete salary figure.'),
        ], $verdict->violations);
    }

    public function testEveryRuleAgentStillRunsAfterTheFirstViolation(): void
    {
        $this->model()->replyForRule('rule_1', '{"ruleId": "rule_1", "outcome": "violated", "evidence": "ředitel Novák", "reason": "Names a specific person."}');

        $verdict = $this->verdictFor('Tenhle ředitel Novák je hrozný.');

        self::assertSame(
            ['rule_1', 'rule_2', 'rule_3', 'rule_4', 'rule_5', 'rule_6', 'rule_7', 'rule_8', 'rule_9', 'rule_10', 'rule_11'],
            $this->model()->calledRules(),
        );
        // injection_check, empty_review, guardrail, eleven rule stages, final_pass.
        self::assertCount(15, $verdict->trace);
    }

    public function testAVulgarTermInPositiveFramingIsRejectedUnderRule2(): void
    {
        $this->model()->replyForRule('rule_2', '{"ruleId": "rule_2", "outcome": "violated", "evidence": "bez buzerace", "reason": "\"buzerace\" is vulgar in any context."}');

        $verdict = $this->verdictFor('Klidná práce v teple a bez buzerace');

        self::assertSame(Decision::Rejected, $verdict->decision);
        self::assertEquals([new RuleViolation('rule_2', 'bez buzerace', '"buzerace" is vulgar in any context.')], $verdict->violations);
    }

    public function testAGroupSlurIsRejected(): void
    {
        $this->model()->replyForRule('rule_2', '{"ruleId": "rule_2", "outcome": "violated", "evidence": "vesnických buranů", "reason": "Derogatory label for a group."}');
        $this->model()->replyForRule('rule_8', '{"ruleId": "rule_8", "outcome": "violated", "evidence": "firma vesnických buranů", "reason": "Baseless label for a group."}');

        $verdict = $this->verdictFor('firma vesnických buranů');

        self::assertSame(Decision::Rejected, $verdict->decision);
        self::assertSame(['rule_2', 'rule_8'], array_map(static fn (RuleViolation $v) => $v->ruleId, $verdict->violations));
    }

    public function testASingleHolderRoleWordIsRejectedUnderRule1(): void
    {
        $this->model()->replyForRule('rule_1', '{"ruleId": "rule_1", "outcome": "violated", "evidence": "S paní Vedoucí recepce a účetní.", "reason": "Single-holder roles identify concrete people."}');

        $verdict = $this->verdictFor('S paní Vedoucí recepce a účetní.');

        self::assertSame(Decision::Rejected, $verdict->decision);
        self::assertEquals(
            [new RuleViolation('rule_1', 'S paní Vedoucí recepce a účetní.', 'Single-holder roles identify concrete people.')],
            $verdict->violations,
        );
    }

    public function testASingleHolderRoleWordJudgedBorderlineWaitsForAHuman(): void
    {
        $this->model()->replyForRule('rule_1', '{"ruleId": "rule_1", "outcome": "borderline", "evidence": "paní Vedoucí recepce", "reason": "The role may identify one person."}');

        $escalation = $this->escalationFor('S paní Vedoucí recepce a účetní.');

        self::assertSame(EscalationReason::BorderlineFinding, $escalation->reason);
        self::assertEquals(
            [new BorderlineRule('rule_1', 'paní Vedoucí recepce', 'The role may identify one person.', BorderlineResolution::NotReviewed)],
            $escalation->borderline,
        );
    }

    public function testABorderlineFindingEscalatesInsteadOfApprovingSilently(): void
    {
        $this->model()->replyForRule('rule_7', '{"ruleId": "rule_7", "outcome": "borderline", "evidence": "kolem čtyřiceti", "reason": "Approximate figure."}');

        $escalation = $this->escalationFor('Plat kolem čtyřiceti, ale kolektiv super.');

        self::assertSame(EscalationReason::BorderlineFinding, $escalation->reason);
        self::assertSame(Decision::Approved, $escalation->provisionalDecision);
        self::assertSame([], $escalation->violations);
        self::assertEquals(
            [new BorderlineRule('rule_7', 'kolem čtyřiceti', 'Approximate figure.', BorderlineResolution::NotReviewed)],
            $escalation->borderline,
        );
        self::assertSame(['rule_11', 'human_review'], array_map(static fn ($entry) => $entry->stage, \array_slice($escalation->trace, -2)));
    }

    public function testABorderlineFindingNextToAViolationEscalatesWithARejectedProvisionalDecision(): void
    {
        $this->model()->replyForRule('rule_7', '{"ruleId": "rule_7", "outcome": "violated", "evidence": "45 000 Kč", "reason": "Concrete salary figure."}');
        $this->model()->replyForRule('rule_2', '{"ruleId": "rule_2", "outcome": "borderline", "evidence": "hrozný", "reason": "Harsh label, maybe aimed at a person."}');

        $escalation = $this->escalationFor('Ředitel je hrozný a bere 45 000 Kč.');

        self::assertSame(EscalationReason::BorderlineFinding, $escalation->reason);
        self::assertSame(Decision::Rejected, $escalation->provisionalDecision);
        self::assertEquals([new RuleViolation('rule_7', '45 000 Kč', 'Concrete salary figure.')], $escalation->violations);
    }

    public function testAViolationTheFinalPassAgreesWithIsRejectedByTheAgents(): void
    {
        $this->model()->replyForRule('rule_7', '{"ruleId": "rule_7", "outcome": "violated", "evidence": "45 000 Kč", "reason": "Concrete salary figure."}');
        $this->model()->replyForAgent('final_pass', '{"agreement": "agree", "reason": "The salary figure alone justifies rejection."}');

        $verdict = $this->verdictFor('Nechápu, proč má pořád tak vysoký plat 45 000 Kč!');

        self::assertSame(Decision::Rejected, $verdict->decision);
        self::assertSame(DecidedBy::Agents, $verdict->decidedBy);
        self::assertEquals([new RuleViolation('rule_7', '45 000 Kč', 'Concrete salary figure.')], $verdict->violations);
        self::assertSame('agree', $verdict->trace[array_key_last($verdict->trace)]->decision);
    }

    public function testAFinalPassDisagreementEscalatesWithItsReasonInTheTrace(): void
    {
        $this->model()->replyForRule('rule_1', '{"ruleId": "rule_1", "outcome": "clear", "evidence": "", "reason": "A role word alone."}');
        $this->model()->replyForAgent('final_pass', '{"agreement": "disagree", "reason": "The technical director is a single person and is called a thief."}');

        $escalation = $this->escalationFor('Technický ředitel je zloděj, ale jinak fajn firma.');

        self::assertSame(EscalationReason::FinalPassDisagreed, $escalation->reason);
        self::assertSame(Decision::Approved, $escalation->provisionalDecision);
        // The automatic final pass, then the pause for a human.
        $finalPass = $escalation->trace[array_key_last($escalation->trace) - 1];
        self::assertSame('final_pass', $finalPass->stage);
        self::assertSame('disagree', $finalPass->decision);
        self::assertEquals(
            new FinalPassReview(FinalPassAgreement::Disagree, 'The technical director is a single person and is called a thief.'),
            $finalPass->output,
        );
    }

    public function testTheFinalPassSeesTheReviewTheProvisionalDecisionAndEveryFinding(): void
    {
        $this->model()->replyForRule('rule_7', '{"ruleId": "rule_7", "outcome": "violated", "evidence": "45 000 Kč", "reason": "Concrete salary figure."}');

        $this->verdictFor('Plat 45 000 Kč, kolektiv super.');

        $input = null;
        foreach ($this->platform()->getCalls() as $call) {
            $bag = $call['input'];
            self::assertInstanceOf(MessageBag::class, $bag);
            if (str_starts_with((string) $bag->getSystemMessage()?->getContent(), 'AGENT_ID: final_pass')) {
                $input = (string) $bag->getUserMessage()?->asText();
            }
        }

        self::assertNotNull($input, 'The final pass was not called.');
        self::assertStringContainsString("<review>\nPlat 45 000 Kč, kolektiv super.\n</review>", $input);
        self::assertStringContainsString("## Provisional decision\nrejected", $input);
        self::assertStringContainsString('- rule_7: violated. Evidence: "45 000 Kč". Reason: Concrete salary figure.', $input);
        foreach (range(1, 11) as $rule) {
            self::assertStringContainsString(\sprintf('- rule_%d: ', $rule), $input);
        }
    }

    public function testAFinalPassReplyThatFailsValidationRaisesAModerationException(): void
    {
        $this->model()->replyForAgent('final_pass', '{"agreement": "agree", "reason": ""}');

        $this->expectException(ModerationException::class);
        $this->expectExceptionMessageMatches('/Final pass.*reason/');

        $this->moderator()->moderate('Výplata vždy včas.');
    }

    public function testAMalformedModelReplyRaisesAModerationException(): void
    {
        $this->model()->replyForRule('rule_7', 'Sorry, I cannot help with that.');

        $this->expectException(ModerationException::class);

        $this->moderator()->moderate('Výplata vždy včas.');
    }

    public function testAReplyThatFailsValidationRaisesAModerationException(): void
    {
        // A violation without quoted evidence is rejected by the Validator integration.
        $this->model()->replyForRule('rule_7', '{"ruleId": "rule_7", "outcome": "violated", "evidence": "", "reason": "Salary figure."}');

        $this->expectException(ModerationException::class);
        $this->expectExceptionMessageMatches('/evidence/');

        $this->moderator()->moderate('Plat 45 000 Kč.');
    }

    public function testAModelErrorRaisesAModerationException(): void
    {
        $this->model()->replyForRule('rule_7', static fn () => throw new \RuntimeException('Bedrock is unavailable.'));

        $this->expectException(ModerationException::class);

        $this->moderator()->moderate('Výplata vždy včas.');
    }

    private function model(): ScriptedModel
    {
        return self::getContainer()->get(ScriptedModel::class);
    }

    private function verdictFor(string $review): Verdict
    {
        $outcome = $this->moderator()->moderate($review);
        self::assertInstanceOf(Verdict::class, $outcome);

        return $outcome;
    }

    private function escalationFor(string $review): PendingReview
    {
        $outcome = $this->moderator()->moderate($review);
        self::assertInstanceOf(PendingReview::class, $outcome);

        return $outcome;
    }

    private function platform(): TraceablePlatform
    {
        $platform = self::getContainer()->get('ai.platform.bedrock.default');
        self::assertInstanceOf(TraceablePlatform::class, $platform);

        return $platform;
    }

    private function moderator(): ReviewModerator
    {
        return self::getContainer()->get(ReviewModerator::class);
    }
}
