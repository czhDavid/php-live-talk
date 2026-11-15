<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Moderation\HumanReview\PendingReview;
use App\Moderation\ReviewModerator;
use App\Tests\Support\ScriptedModel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class PendingReviewCommandsTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
        self::getContainer()->get('cache.pending_reviews')->clear();
        self::getContainer()->get(ScriptedModel::class)->replyClearForUnscriptedRules();
    }

    public function testTheListSaysSoWhenNothingIsPending(): void
    {
        $tester = $this->command('app:pending-reviews');

        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('No pending reviews.', $tester->getDisplay());
    }

    public function testTheListShowsEachPendingReviewWithItsBorderlineRules(): void
    {
        $pending = $this->borderlineReview();

        $tester = $this->command('app:pending-reviews');
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertStringContainsString($pending->id, $display);
        self::assertStringContainsString('borderline_finding', $display);
        self::assertStringContainsString('Plat kolem čtyřiceti, ale kolektiv super.', $display);
        self::assertStringContainsString('Borderline rule_7: "kolem čtyřiceti"', $display);
    }

    public function testResolvingPerRuleResumesTheRunAndPrintsTheHumanVerdict(): void
    {
        $pending = $this->borderlineReview();

        $tester = $this->command('app:resolve-review');
        $tester->execute(['id' => $pending->id, '--rule' => ['rule_7=clear'], '--note' => 'Only a rough range.']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertStringContainsString('Stage: final_pass', $display);
        self::assertMatchesRegularExpression('/Decision\s+approved/', $display);
        self::assertMatchesRegularExpression('/Decided by\s+human/', $display);
        self::assertStringContainsString('cleared_by_human', $display);
        self::assertSame([], self::getContainer()->get(ReviewModerator::class)->pendingReviews());
    }

    public function testResolvingTheWholeReviewRejectsIt(): void
    {
        $pending = $this->borderlineReview();

        $tester = $this->command('app:resolve-review');
        $tester->execute(['id' => $pending->id, '--reject' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertMatchesRegularExpression('/Decision\s+rejected/', $tester->getDisplay());
        self::assertStringContainsString('review_rejected_by_human', $tester->getDisplay());
    }

    public function testResolvingAnUnknownReviewFailsWithAClearError(): void
    {
        $tester = $this->command('app:resolve-review');
        $tester->execute(['id' => 'nope', '--approve' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('There is no pending review "nope".', $tester->getDisplay());
    }

    public function testResolvingNeedsExactlyOneKindOfDecision(): void
    {
        $pending = $this->borderlineReview();
        $tester = $this->command('app:resolve-review');

        $tester->execute(['id' => $pending->id, '--approve' => true, '--rule' => ['rule_7=clear']]);
        self::assertSame(Command::INVALID, $tester->getStatusCode());

        $tester->execute(['id' => $pending->id]);
        self::assertSame(Command::INVALID, $tester->getStatusCode());

        $tester->execute(['id' => $pending->id, '--rule' => ['rule_7=maybe']]);
        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('rule_7=maybe', $tester->getDisplay());

        self::assertCount(1, self::getContainer()->get(ReviewModerator::class)->pendingReviews());
    }

    private function borderlineReview(): PendingReview
    {
        self::getContainer()->get(ScriptedModel::class)->replyForRule('rule_7', '{"ruleId": "rule_7", "outcome": "borderline", "evidence": "kolem čtyřiceti", "reason": "Approximate figure."}');
        $pending = self::getContainer()->get(ReviewModerator::class)->moderate('Plat kolem čtyřiceti, ale kolektiv super.');
        self::assertInstanceOf(PendingReview::class, $pending);

        return $pending;
    }

    private function command(string $name): CommandTester
    {
        return new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find($name));
    }
}
