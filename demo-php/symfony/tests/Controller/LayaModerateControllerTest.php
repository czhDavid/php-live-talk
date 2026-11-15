<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\Support\ScriptedLaya;
use App\Tests\Support\ScriptedModel;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The moderate page at /laya: the same page and pipeline as /, with Laya checking the rules.
 */
final class LayaModerateControllerTest extends WebTestCase
{
    public function testSubmittingAReviewOnLayaRendersLayaRuleCardsAndTheVerdict(): void
    {
        $client = $this->client();
        $this->laya()->violationProbability('rule_7', 0.88);

        $crawler = $client->request('GET', '/laya');
        $client->submit($crawler->selectButton('Moderate')->form(['review[text]' => 'Nechápu, proč má pořád tak vysoký plat 45 000 Kč!']));

        self::assertResponseIsSuccessful();
        self::assertRouteSame('app_moderate_laya');
        self::assertSelectorTextContains('[data-test=verdict]', 'rejected');
        self::assertSelectorTextContains('[data-stage=rule_7]', 'violated');
        self::assertSelectorTextContains('[data-stage=rule_7]', '0.88');
        self::assertSelectorCount(11, '.step.kind-rule [data-stage^=rule_]');
        self::assertSelectorTextContains('.step.kind-rule h3', '11 Laya questions');
        self::assertSelectorTextContains('[data-stage=guardrail]', 'clean');
        self::assertSelectorTextContains('.step.kind-final [data-stage=final_pass]', 'agree');
        self::assertSame([], $this->claude()->calledRules());
    }

    public function testTheOriginalPageStillChecksRulesWithClaudeAgents(): void
    {
        $client = $this->client();

        $crawler = $client->request('GET', '/');
        $client->submit($crawler->selectButton('Moderate')->form(['review[text]' => 'Výplata vždy včas a kolektiv super.']));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.step.kind-rule h3', '11 agents');
        self::assertSame([], $this->laya()->calledRules());
    }

    public function testTheEngineSwitchMarksTheCurrentEngineAndCarriesTheReviewOver(): void
    {
        $client = $this->client();

        $crawler = $client->request('GET', '/laya');
        self::assertSelectorTextContains('[data-test=engine-switch] [aria-current=page]', 'Laya');
        $client->submit($crawler->selectButton('Moderate')->form(['review[text]' => 'Výplata vždy včas a kolektiv super.']));

        $crawler = $client->click($client->getCrawler()->filter('[data-test=engine-switch] a')->selectLink('Rules: Claude agents')->link());

        self::assertRouteSame('app_moderate');
        self::assertSelectorTextContains('[data-test=engine-switch] [aria-current=page]', 'Claude agents');
        self::assertStringContainsString('Výplata vždy včas a kolektiv super.', $crawler->filter('textarea')->text());
        self::assertSelectorNotExists('[data-test=verdict]');
    }

    public function testTheSiteNavLinksToTheLayaPage(): void
    {
        $client = $this->client();

        $crawler = $client->request('GET', '/pending');
        $client->click($crawler->filter('nav.site-nav')->selectLink('Moderate (Laya)')->link());

        self::assertRouteSame('app_moderate_laya');
        self::assertSelectorTextSame('nav.site-nav [aria-current=page]', 'Moderate (Laya)');
    }

    public function testSamplesOnLayaStayOnLaya(): void
    {
        $client = $this->client();

        $crawler = $client->request('GET', '/laya');
        $client->click($crawler->filter('[data-test=samples] a')->first()->link());

        self::assertRouteSame('app_moderate_laya');
        self::assertResponseIsSuccessful();
    }

    public function testAnOllamaFailureShowsAnErrorAndNoVerdict(): void
    {
        $client = $this->client();
        $this->laya()->failWith(new \RuntimeException('Cannot connect to the Ollama API.'));

        $crawler = $client->request('GET', '/laya');
        $client->submit($crawler->selectButton('Moderate')->form(['review[text]' => 'Výplata vždy včas a kolektiv super.']));

        self::assertResponseStatusCodeSame(502);
        self::assertSelectorTextContains('[data-test=error]', 'Cannot connect to the Ollama API.');
        self::assertSelectorNotExists('[data-test=verdict]');
    }

    /**
     * One kernel for the whole test, so scripted replies survive the requests.
     */
    private function client(): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->get('cache.pending_reviews')->clear();
        $this->claude()->replyClearForUnscriptedRules();

        return $client;
    }

    private function laya(): ScriptedLaya
    {
        return self::getContainer()->get(ScriptedLaya::class);
    }

    private function claude(): ScriptedModel
    {
        return self::getContainer()->get(ScriptedModel::class);
    }
}
