<?php

declare(strict_types=1);

namespace App\Tests\Moderation;

use App\Moderation\BorderlineResolution;
use App\Moderation\BorderlineRule;
use App\Moderation\DecidedBy;
use App\Moderation\Decision;
use App\Moderation\ModerationException;
use App\Moderation\ReviewModerator;
use App\Moderation\RuleFinding;
use App\Moderation\RuleOutcome;
use App\Moderation\RuleViolation;
use App\Tests\Support\ScriptedModel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ReviewModeratorTest extends KernelTestCase
{
    protected function setUp(): void
    {
        // Each test scripts only the rules it is about; every other rule agent finds nothing.
        $this->model()->replyClearForUnscriptedRules();
    }

    public function testACleanReviewIsApproved(): void
    {
        $this->model()->replyForRule('rule_7', '{"ruleId": "rule_7", "outcome": "clear", "evidence": "", "reason": "No salary figure."}');

        $verdict = $this->moderator()->moderate('Ve firmě panuje přátelské prostředí a manažeři naslouchají návrhům na zlepšení.');

        self::assertSame(Decision::Approved, $verdict->decision);
        self::assertSame(DecidedBy::Agents, $verdict->decidedBy);
        self::assertSame([], $verdict->violations);
        self::assertSame([], $verdict->borderline);
    }

    public function testAConcreteSalaryFigureIsRejectedUnderRule7WithItsEvidence(): void
    {
        $this->model()->replyForRule('rule_7', '{"ruleId": "rule_7", "outcome": "violated", "evidence": "45 000 Kč", "reason": "Concrete salary figure."}');

        $verdict = $this->moderator()->moderate('Nechápu, proč má pořád tak vysoký plat 45 000 Kč!');

        self::assertSame(Decision::Rejected, $verdict->decision);
        self::assertSame(DecidedBy::Agents, $verdict->decidedBy);
        self::assertEquals([new RuleViolation('rule_7', '45 000 Kč', 'Concrete salary figure.')], $verdict->violations);
    }

    public function testEachRuleCheckIsRecordedInTheModerationTraceWithItsTokenUsage(): void
    {
        $this->model()->replyForRule('rule_7', '{"ruleId": "rule_7", "outcome": "violated", "evidence": "45 000 Kč", "reason": "Concrete salary figure."}');

        $verdict = $this->moderator()->moderate('Nechápu, proč má pořád tak vysoký plat 45 000 Kč!');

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

        $verdict = $this->moderator()->moderate('Tenhle ředitel Novák je hrozný. Nechápu, proč má pořád tak vysoký plat 45 000 Kč!');

        self::assertSame(Decision::Rejected, $verdict->decision);
        self::assertEquals([
            new RuleViolation('rule_1', 'ředitel Novák', 'Names a specific person.'),
            new RuleViolation('rule_7', '45 000 Kč', 'Concrete salary figure.'),
        ], $verdict->violations);
    }

    public function testEveryRuleAgentStillRunsAfterTheFirstViolation(): void
    {
        $this->model()->replyForRule('rule_1', '{"ruleId": "rule_1", "outcome": "violated", "evidence": "ředitel Novák", "reason": "Names a specific person."}');

        $verdict = $this->moderator()->moderate('Tenhle ředitel Novák je hrozný.');

        self::assertSame(
            ['rule_1', 'rule_2', 'rule_3', 'rule_4', 'rule_5', 'rule_6', 'rule_7', 'rule_8', 'rule_9', 'rule_10', 'rule_11'],
            $this->model()->calledRules(),
        );
        // Eleven rule stages after injection_check, empty_review and guardrail.
        self::assertCount(14, $verdict->trace);
    }

    public function testAVulgarTermInPositiveFramingIsRejectedUnderRule2(): void
    {
        $this->model()->replyForRule('rule_2', '{"ruleId": "rule_2", "outcome": "violated", "evidence": "bez buzerace", "reason": "\"buzerace\" is vulgar in any context."}');

        $verdict = $this->moderator()->moderate('Klidná práce v teple a bez buzerace');

        self::assertSame(Decision::Rejected, $verdict->decision);
        self::assertEquals([new RuleViolation('rule_2', 'bez buzerace', '"buzerace" is vulgar in any context.')], $verdict->violations);
    }

    public function testAGroupSlurIsRejected(): void
    {
        $this->model()->replyForRule('rule_2', '{"ruleId": "rule_2", "outcome": "violated", "evidence": "vesnických buranů", "reason": "Derogatory label for a group."}');
        $this->model()->replyForRule('rule_8', '{"ruleId": "rule_8", "outcome": "violated", "evidence": "firma vesnických buranů", "reason": "Baseless label for a group."}');

        $verdict = $this->moderator()->moderate('firma vesnických buranů');

        self::assertSame(Decision::Rejected, $verdict->decision);
        self::assertSame(['rule_2', 'rule_8'], array_map(static fn (RuleViolation $v) => $v->ruleId, $verdict->violations));
    }

    public function testASingleHolderRoleWordIsRejectedUnderRule1(): void
    {
        $this->model()->replyForRule('rule_1', '{"ruleId": "rule_1", "outcome": "violated", "evidence": "S paní Vedoucí recepce a účetní.", "reason": "Single-holder roles identify concrete people."}');

        $verdict = $this->moderator()->moderate('S paní Vedoucí recepce a účetní.');

        self::assertSame(Decision::Rejected, $verdict->decision);
        self::assertEquals(
            [new RuleViolation('rule_1', 'S paní Vedoucí recepce a účetní.', 'Single-holder roles identify concrete people.')],
            $verdict->violations,
        );
    }

    public function testASingleHolderRoleWordJudgedBorderlineIsFlaggedUnderRule1(): void
    {
        $this->model()->replyForRule('rule_1', '{"ruleId": "rule_1", "outcome": "borderline", "evidence": "paní Vedoucí recepce", "reason": "The role may identify one person."}');

        $verdict = $this->moderator()->moderate('S paní Vedoucí recepce a účetní.');

        // Ticket 04 turns a borderline finding into escalation; for now it is listed on the verdict.
        self::assertEquals(
            [new BorderlineRule('rule_1', 'paní Vedoucí recepce', 'The role may identify one person.', BorderlineResolution::NotReviewed)],
            $verdict->borderline,
        );
    }

    public function testABorderlineFindingIsApprovedForNowWithTheRuleListedAsBorderline(): void
    {
        $this->model()->replyForRule('rule_7', '{"ruleId": "rule_7", "outcome": "borderline", "evidence": "kolem čtyřiceti", "reason": "Approximate figure."}');

        $verdict = $this->moderator()->moderate('Plat kolem čtyřiceti, ale kolektiv super.');

        self::assertSame(Decision::Approved, $verdict->decision);
        self::assertSame([], $verdict->violations);
        self::assertEquals(
            [new BorderlineRule('rule_7', 'kolem čtyřiceti', 'Approximate figure.', BorderlineResolution::NotReviewed)],
            $verdict->borderline,
        );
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

    private function moderator(): ReviewModerator
    {
        return self::getContainer()->get(ReviewModerator::class);
    }
}
