<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Moderation\HumanReview\PendingReview;
use App\Moderation\ReviewModerator;
use App\Tests\Support\ScriptedModel;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Lock\LockFactory;

final class PendingReviewsControllerTest extends WebTestCase
{
    private const string BORDERLINE_SALARY = '{"ruleId": "rule_7", "outcome": "borderline", "evidence": "kolem čtyřiceti", "reason": "Approximate figure."}';

    public function testTheListSaysSoWhenNothingIsWaiting(): void
    {
        $client = $this->client();

        $client->request('GET', '/pending');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test=empty]', 'No reviews are waiting for a human.');
    }

    public function testTheListShowsEveryWaitingReviewAndLinksToIt(): void
    {
        $client = $this->client();
        $this->model()->replyForRule('rule_7', self::BORDERLINE_SALARY);
        $first = $this->moderate('Plat kolem čtyřiceti, ale kolektiv super.');
        $second = $this->moderate('Plat kolem čtyřiceti, vedení nic moc.');

        $crawler = $client->request('GET', '/pending');

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(2, '[data-test=pending-item]');
        self::assertSelectorTextContains('[data-test=pending-item]:nth-child(1)', 'Plat kolem čtyřiceti, ale kolektiv super.');
        self::assertSelectorTextContains('[data-test=pending-item]:nth-child(1)', 'borderline finding');
        self::assertSelectorTextContains('[data-test=pending-item]:nth-child(2)', 'Plat kolem čtyřiceti, vedení nic moc.');

        $client->click($crawler->filter('[data-test=pending-item]:nth-child(2) a')->link());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test=input]', 'Plat kolem čtyřiceti, vedení nic moc.');
        self::assertStringEndsWith('/pending/'.$second->id, (string) $client->getRequest()->getUri());
        self::assertNotSame($first->id, $second->id);
    }

    public function testTheDetailPageShowsTheReviewTheGuardrailAndEveryFindingWithBorderlineOnesHighlighted(): void
    {
        $client = $this->client();
        $this->model()->replyForRule('rule_7', self::BORDERLINE_SALARY);
        $pending = $this->moderate('Plat kolem čtyřiceti, ale kolektiv super.');

        $client->request('GET', '/pending/'.$pending->id);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test=input]', 'Plat kolem čtyřiceti, ale kolektiv super.');
        self::assertSelectorTextContains('[data-stage=guardrail]', 'clean');
        self::assertSelectorCount(11, '.step.kind-rule [data-stage^=rule_]');
        self::assertSelectorCount(1, '.step.kind-rule .is-borderline');
        self::assertSelectorTextContains('.is-borderline[data-stage=rule_7] blockquote', 'kolem čtyřiceti');
        self::assertSelectorTextContains('.step.is-stop [data-test=stop]', 'Waiting for human');
        self::assertSelectorTextContains('[data-test=resolve-form] [data-rule=rule_7]', 'Approximate figure.');
        self::assertSelectorNotExists('[data-test=resolve-link]');
    }

    public function testResolvingRuleByRuleShowsTheHumanVerdictWithItsTraceAndEmptiesTheList(): void
    {
        $client = $this->client();
        $this->model()->replyForRule('rule_7', self::BORDERLINE_SALARY);
        $pending = $this->moderate('Plat kolem čtyřiceti, ale kolektiv super.');

        $crawler = $client->request('GET', '/pending');
        $crawler = $client->click($crawler->filter('[data-test=pending-item] a')->link());
        $crawler = $client->submit($crawler->selectButton('Resolve rule by rule')->form([
            'resolve[rules][rule_7]' => 'violated',
            'resolve[note]' => 'Close enough to a real figure.',
        ]));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test=resolved]', 'rejected');
        self::assertSelectorTextContains('[data-test=verdict]', 'rejected');
        self::assertSelectorTextContains('[data-test=verdict]', 'human');
        self::assertSelectorTextContains('[data-test=verdict]', 'violated by human');
        // A rule the human marked violated is listed once, as a violation tagged "violated by human".
        self::assertCount(1, $crawler->filter('[data-test=verdict] li')->reduce(static fn ($li): bool => str_contains($li->text(), 'rule_7')));
        self::assertStringContainsString('violated by human', $crawler->filter('[data-test=verdict-violations]')->text());
        self::assertSelectorNotExists('[data-test=verdict-borderline]');
        $humanDecision = $crawler->filter('.step.kind-human [data-stage=human_review]')->last()->text();
        self::assertStringContainsString('violated', $humanDecision);
        self::assertStringContainsString('Close enough to a real figure.', $humanDecision);
        self::assertSelectorTextContains('.step.kind-final [data-stage=final_pass]', 'agree');
        self::assertSelectorNotExists('[data-test=resolve-form]');

        $client->request('GET', '/pending');
        self::assertSelectorExists('[data-test=empty]');
        self::assertSame([], self::getContainer()->get(ReviewModerator::class)->pendingReviews());
        self::assertNotSame('', $pending->id);
    }

    public function testRuleByRuleNeedsADecisionForEveryBorderlineRule(): void
    {
        $client = $this->client();
        $this->model()->replyForRule('rule_7', self::BORDERLINE_SALARY);
        $this->model()->replyForRule('rule_1', '{"ruleId": "rule_1", "outcome": "borderline", "evidence": "Ředitel", "reason": "One person holds the role."}');
        $pending = $this->moderate('Ředitel bere kolem čtyřiceti.');

        $crawler = $client->request('GET', '/pending/'.$pending->id);
        $client->submit($crawler->selectButton('Resolve rule by rule')->form(['resolve[rules][rule_7]' => 'clear']));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-rule=rule_1]', 'Decide rule_1, or approve or reject the whole review.');
        self::assertSelectorExists('[data-test=resolve-form]');
        self::assertCount(1, self::getContainer()->get(ReviewModerator::class)->pendingReviews());
    }

    public function testApprovingTheWholeReviewIgnoresAnyRuleChoices(): void
    {
        $client = $this->client();
        $this->model()->replyForRule('rule_7', self::BORDERLINE_SALARY);
        $pending = $this->moderate('Plat kolem čtyřiceti, ale kolektiv super.');

        $crawler = $client->request('GET', '/pending/'.$pending->id);
        $client->submit($crawler->selectButton('Approve whole review')->form(['resolve[rules][rule_7]' => 'violated']));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test=verdict]', 'approved');
        self::assertSelectorTextContains('[data-test=verdict]', 'review approved by human');
    }

    public function testASuspiciousReviewCanOnlyBeDecidedAsAWhole(): void
    {
        $client = $this->client();
        $this->model()->replyForAgent('guardrail', '{"outcome": "suspicious", "evidence": "pro moderátora", "reason": "Might address the moderator."}');
        $pending = $this->moderate('Poznámka pro moderátora: firma je skvělá.');

        $crawler = $client->request('GET', '/pending/'.$pending->id);

        self::assertSelectorNotExists('[data-test=resolve-form] fieldset');
        self::assertSelectorTextContains('[data-test=resolve-form]', 'the rule checks did not run');
        self::assertSelectorTextContains('[data-test=escalation]', 'no provisional decision');
        self::assertCount(0, $crawler->selectButton('Resolve rule by rule'));

        $client->submit($crawler->selectButton('Reject whole review')->form());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test=verdict]', 'rejected');
        self::assertSelectorTextContains('[data-test=verdict]', 'human');
    }

    public function testResolvingAnAlreadyResolvedReviewShowsAClearError(): void
    {
        $client = $this->client();
        $this->model()->replyForRule('rule_7', self::BORDERLINE_SALARY);
        $pending = $this->moderate('Plat kolem čtyřiceti, ale kolektiv super.');
        $crawler = $client->request('GET', '/pending/'.$pending->id);
        $staleForm = $crawler->selectButton('Approve whole review')->form();
        $client->submit($staleForm);
        self::assertResponseIsSuccessful();

        $client->submit($staleForm);

        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('[data-test=error]', 'was already resolved, or there is no such review');
        self::assertSelectorTextContains('[data-test=error]', $pending->id);
    }

    public function testAReviewBeingResolvedBySomeoneElseShowsAFriendlyMessageAndStaysPending(): void
    {
        $client = $this->client();
        $this->model()->replyForRule('rule_7', self::BORDERLINE_SALARY);
        $pending = $this->moderate('Plat kolem čtyřiceti, ale kolektiv super.');
        $crawler = $client->request('GET', '/pending/'.$pending->id);
        $otherModerator = self::getContainer()->get(LockFactory::class)->createLock('pending_review.'.$pending->id);
        self::assertTrue($otherModerator->acquire());

        try {
            $client->submit($crawler->selectButton('Reject whole review')->form());
        } finally {
            $otherModerator->release();
        }

        self::assertResponseStatusCodeSame(409);
        self::assertSelectorTextContains('[data-test=error]', 'is being resolved by someone else right now');
        self::assertSelectorExists('[data-test=resolve-form]');
        self::assertCount(1, self::getContainer()->get(ReviewModerator::class)->pendingReviews());
    }

    public function testTheModeratePagesWaitingCardLinksToTheResolvePage(): void
    {
        $client = $this->client();
        $this->model()->replyForRule('rule_7', self::BORDERLINE_SALARY);
        $crawler = $client->request('GET', '/');
        $crawler = $client->submit($crawler->selectButton('Moderate')->form(['review[text]' => 'Plat kolem čtyřiceti, ale kolektiv super.']));

        $client->click($crawler->filter('[data-test=resolve-link] a')->first()->link());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-test=resolve-form]');
        self::assertSelectorTextContains('[data-test=input]', 'Plat kolem čtyřiceti, ale kolektiv super.');
    }

    private function moderate(string $review): PendingReview
    {
        $pending = self::getContainer()->get(ReviewModerator::class)->moderate($review);
        self::assertInstanceOf(PendingReview::class, $pending);

        return $pending;
    }

    private function client(): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->get('cache.pending_reviews')->clear();
        $this->model()->replyClearForUnscriptedRules();

        return $client;
    }

    private function model(): ScriptedModel
    {
        return self::getContainer()->get(ScriptedModel::class);
    }
}
