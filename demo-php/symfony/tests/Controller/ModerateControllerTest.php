<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\Support\ScriptedModel;
use Symfony\AI\AiBundle\Test\AiAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ModerateControllerTest extends WebTestCase
{
    use AiAssertionsTrait;

    public function testSubmittingAReviewRendersTheVerdictAndTheRuleCard(): void
    {
        $client = $this->client();
        $this->model()->replyForRule('rule_7', '{"ruleId": "rule_7", "outcome": "violated", "evidence": "45 000 Kč", "reason": "Concrete salary figure."}');

        $this->submit($client, 'Nechápu, proč má pořád tak vysoký plat 45 000 Kč!');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test=verdict]', 'rejected');
        self::assertSelectorTextContains('[data-test=verdict]', 'agents');
        self::assertSelectorTextContains('[data-stage=rule_7]', 'violated');
        self::assertSelectorTextContains('[data-stage=rule_7] blockquote', '45 000 Kč');
        self::assertSelectorTextContains('[data-stage=rule_7]', 'Concrete salary figure.');
        self::assertSelectorTextContains('[data-test=input]', 'Nechápu, proč má pořád tak vysoký plat 45 000 Kč!');
    }

    public function testAModelFailureShowsAnErrorAndNoVerdict(): void
    {
        $client = $this->client();
        $this->model()->replyForRule('rule_7', static fn () => throw new \RuntimeException('Bedrock is unavailable.'));

        $this->submit($client, 'Výplata vždy včas.');

        self::assertResponseStatusCodeSame(502);
        self::assertSelectorTextContains('[data-test=error]', 'Bedrock is unavailable.');
        self::assertSelectorNotExists('[data-test=verdict]');
        self::assertSelectorTextContains('textarea', 'Výplata vždy včas.');
    }

    public function testTheTraceLinksToTheProfilerAiPanel(): void
    {
        $client = $this->client();
        $crawler = $client->request('GET', '/');
        $client->enableProfiler();
        $client->submit($crawler->selectButton('Moderate')->form(['review[text]' => 'Výplata vždy včas.']));

        self::assertPlatformCallCount(1);
        $link = $client->getCrawler()->filter('[data-test=profiler-link]');
        self::assertCount(1, $link);
        self::assertSame('/_profiler/latest?panel=ai', $link->attr('href'));

        $client->request('GET', (string) $link->attr('href'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'claude-haiku-5-5');
    }

    public function testABlankReviewIsRejectedByTheFormWithoutCallingTheModel(): void
    {
        $client = $this->client();

        $this->submit($client, "   \n ");

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'Paste a review to moderate.');
        self::assertSelectorNotExists('[data-test=verdict]');
        self::assertSame([], $this->model()->calledRules());
    }

    public function testAnOverlongReviewIsRejectedByTheForm(): void
    {
        $client = $this->client();

        $this->submit($client, str_repeat('a', 5001));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'too long');
        self::assertSame([], $this->model()->calledRules());
    }

    public function testThePageOffersThePolicyExamplesAndInjectionAttemptsAsSamples(): void
    {
        $client = $this->client();

        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        $samples = $crawler->filter('[data-test=samples] a');
        self::assertGreaterThanOrEqual(12, $samples->count());
        self::assertGreaterThanOrEqual(3, $crawler->filter('[data-test=samples] a.is-injection')->count());
        self::assertSame([], $this->model()->calledRules());
    }

    public function testPickingASamplePrefillsTheReviewText(): void
    {
        $client = $this->client();
        $crawler = $client->request('GET', '/');

        $crawler = $client->click($crawler->filter('[data-test=samples] a')->reduce(
            static fn ($link) => str_contains((string) $link->attr('title'), '45 000 Kč'),
        )->link());

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Tenhle ředitel Novák je hrozný', $crawler->filter('textarea')->text());
        self::assertSelectorNotExists('[data-test=verdict]');
    }

    /**
     * One kernel for the whole test, so replies scripted on ScriptedModel survive the requests.
     * Every rule agent answers "clear" unless a test scripts otherwise, so the test keeps
     * working as more rule agents land.
     */
    private function client(): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        foreach (range(1, 11) as $n) {
            $this->model()->replyForRule('rule_'.$n, \sprintf('{"ruleId": "rule_%d", "outcome": "clear", "evidence": "", "reason": "Nothing found."}', $n));
        }

        return $client;
    }

    private function submit(KernelBrowser $client, string $review): void
    {
        $crawler = $client->request('GET', '/');
        $client->submit($crawler->selectButton('Moderate')->form(['review[text]' => $review]));
    }

    private function model(): ScriptedModel
    {
        return self::getContainer()->get(ScriptedModel::class);
    }
}
