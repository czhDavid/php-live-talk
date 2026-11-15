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
use Symfony\AI\Platform\TraceablePlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ReviewModeratorTest extends KernelTestCase
{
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

        $ruleEntries = array_values(array_filter($verdict->trace, static fn ($entry): bool => 'rule_7' === $entry->stage));
        self::assertCount(1, $ruleEntries);
        $entry = $ruleEntries[0];
        self::assertSame('rule_7', $entry->stage);
        self::assertSame('Nechápu, proč má pořád tak vysoký plat 45 000 Kč!', $entry->inputSummary);
        self::assertEquals(new RuleFinding('rule_7', RuleOutcome::Violated, '45 000 Kč', 'Concrete salary figure.'), $entry->output);
        self::assertSame('violated', $entry->decision);
        self::assertGreaterThanOrEqual(0.0, $entry->durationMs);
        self::assertSame(120, $entry->tokenUsage?->getPromptTokens());
        self::assertSame(30, $entry->tokenUsage->getCompletionTokens());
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

    public function testEveryAgentCallsTheModelWithThinkingDisabled(): void
    {
        $this->model()->replyForRule('rule_7', '{"ruleId": "rule_7", "outcome": "clear", "evidence": "", "reason": "No salary figure."}');

        $this->moderator()->moderate('Výplata vždy včas.');

        $platform = self::getContainer()->get('ai.platform.bedrock.default');
        self::assertInstanceOf(TraceablePlatform::class, $platform);
        self::assertCount(\count($this->model()->calledAgents()), $platform->getCalls());
        foreach ($platform->getCalls() as $call) {
            $model = $call['model'];
            self::assertIsString($model);
            parse_str((string) parse_url($model, \PHP_URL_QUERY), $options);
            self::assertSame(['type' => 'disabled'], $options['thinking'] ?? null);
            self::assertArrayHasKey('max_tokens', $options);
        }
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
