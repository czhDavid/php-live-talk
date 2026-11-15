<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The evaluation pages render saved run reports. The fixture runs (tests/Fixtures/evaluation/runs)
 * are synthetic: the 10 Czech fixture answers, scored as in EvaluationTest:
 *
 * - 20260110-090000-aaaaaa: finished, only the ticket 08 report keys.
 * - 20260112-090000-bbbbbb: finished, plus cost, latency, a per-question breakdown and correction candidates.
 * - 20260113-090000-cccccc: unfinished, 2 rows written and no report.json yet.
 *
 * Disagreements: 1007 (false rejection by the agents), 1008 (false rejection by the guardrail),
 * 1009 (missed violation, escalated with a provisional approve).
 */
final class EvaluationControllerTest extends WebTestCase
{
    private const string OLDER = '20260110-090000-aaaaaa';
    private const string NEWER = '20260112-090000-bbbbbb';
    private const string UNFINISHED = '20260113-090000-cccccc';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $reportsDir = self::getContainer()->getParameter('app.evaluation.reports_dir');
        \assert(\is_string($reportsDir));
        $filesystem = new Filesystem();
        $filesystem->remove($reportsDir);
        $filesystem->mirror(__DIR__.'/../Fixtures/evaluation/runs', $reportsDir);
    }

    public function testTheRunListShowsSavedRunsNewestFirstWithTheirConfiguration(): void
    {
        $crawler = $this->client->request('GET', '/evaluation');

        self::assertResponseIsSuccessful();
        self::assertSame(
            [self::UNFINISHED, self::NEWER, self::OLDER],
            $crawler->filter('[data-test=run]')->each(static fn ($run): string => (string) $run->attr('data-run-id')),
        );
        $newer = $crawler->filter('[data-run-id="'.self::NEWER.'"]');
        self::assertStringContainsString('tests/Fixtures/evaluation/answers.csv', $newer->text());
        self::assertStringContainsString('sample 10', $newer->text());
        self::assertStringContainsString('seed 7', $newer->text());
        self::assertStringContainsString('70.0 %', $newer->text(), 'headline agreement');
        self::assertStringContainsString('unfinished', $crawler->filter('[data-run-id="'.self::UNFINISHED.'"]')->text());
        self::assertSelectorTextContains('[data-test=gap]', 'Symfony AI');
    }

    public function testAListedRunOpensItsDetail(): void
    {
        $crawler = $this->client->request('GET', '/evaluation');
        $this->client->click($crawler->filter('[data-run-id="'.self::OLDER.'"] a.run-id')->link());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', self::OLDER);
    }

    public function testARunShowsHeadlineMetricsTheConfusionMatrixAndPerRuleMetrics(): void
    {
        $crawler = $this->client->request('GET', '/evaluation/'.self::OLDER);

        self::assertResponseIsSuccessful();
        $headline = $crawler->filter('[data-test=headline]');
        self::assertSame('70.0 %', $headline->filter('[data-metric=agreement] .metric-value')->text());
        self::assertSame('50.0 %', $headline->filter('[data-metric=rejectionPrecision] .metric-value')->text());
        self::assertSame('66.7 %', $headline->filter('[data-metric=rejectionRecall] .metric-value')->text());
        self::assertSame('57.1 %', $headline->filter('[data-metric=rejectionF1] .metric-value')->text());
        self::assertSame('28.6 %', $headline->filter('[data-metric=falseRejectionRate] .metric-value')->text());
        self::assertSame('33.3 %', $headline->filter('[data-metric=missedViolationRate] .metric-value')->text());
        self::assertSame('20.0 %', $headline->filter('[data-metric=escalationRate] .metric-value')->text());
        self::assertSame('75.0 %', $headline->filter('[data-metric=automaticAccuracy] .metric-value')->text());
        self::assertSame('1', $headline->filter('[data-metric=guardrailFalsePositives] .metric-value')->text());

        // human verdict (rows) x pipeline outcome (columns)
        self::assertSame(['4', '2', '1'], $crawler->filter('[data-test=confusion] tr[data-human=approved] td')->each(static fn ($c): string => $c->text()));
        self::assertSame(['0', '2', '1'], $crawler->filter('[data-test=confusion] tr[data-human=rejected] td')->each(static fn ($c): string => $c->text()));

        self::assertSame(['rule_1', '2', '1', '1', '100.0 %', '50.0 %'], $crawler->filter('[data-test=per-rule] tr[data-rule=rule_1] > *')->each(static fn ($c): string => $c->text()));
        self::assertSame(['rule_1', '1'], $crawler->filter('[data-test=rules-fired] tr[data-rule=rule_1] > *')->each(static fn ($c): string => $c->text()));
        self::assertSelectorTextContains('[data-test=gap]', 'Symfony AI');
    }

    public function testSectionsALaterTicketAddsSayNotInThisRunWhenTheReportLacksThem(): void
    {
        $this->client->request('GET', '/evaluation/'.self::OLDER);

        self::assertSelectorTextContains('[data-test=cost]', 'Not in this run');
        self::assertSelectorTextContains('[data-test=breakdowns]', 'Not in this run');
        self::assertSelectorTextContains('[data-test=correction-candidates]', 'Not in this run');
    }

    public function testSectionsALaterTicketAddsRenderWhenTheReportHasThem(): void
    {
        $crawler = $this->client->request('GET', '/evaluation/'.self::NEWER);

        self::assertResponseIsSuccessful();
        $cost = $crawler->filter('[data-test=cost]')->text();
        self::assertSelectorTextContains('[data-cost=estimatedCostUsd]', '$0.0425');
        self::assertSelectorTextContains('[data-cost=tokens]', '15 600 / 3 900');
        self::assertSelectorTextContains('[data-latency=p95Ms]', '2.4 s');
        self::assertSame(
            ['eu.anthropic.claude-haiku-5-5', '120', '14 400', '3 600', '$0.0036'],
            $crawler->filter('[data-test=cost-per-model] tbody tr')->first()->filter('th, td')->each(static fn ($c): string => $c->text()),
        );
        self::assertStringNotContainsString('Not in this run', $cost);
        // examples, human approved / rejected, false rejections, missed violations, agreement, both rates
        self::assertSame(
            ['17', '5', '4', '1', '2', '0', '60.0 %', '50.0 %', '0.0 %'],
            $crawler->filter('[data-test=breakdowns] [data-breakdown=perQuestion] tr[data-key="17"] > *')->each(static fn ($c): string => $c->text()),
        );
        self::assertSame(
            ['151+', '1', '1', '0', '0', '0', '100.0 %', '0.0 %', '–'],
            $crawler->filter('[data-test=breakdowns] [data-breakdown=perLengthBucket] tr[data-key="151+"] > *')->each(static fn ($c): string => $c->text()),
        );

        $candidate = $crawler->filter('[data-test=correction-candidates] tr[data-answer-id="1009"]');
        self::assertStringContainsString('Vedoucí skladu je hrozný.', $candidate->text());
        self::assertStringContainsString('rule_6', $candidate->text());
        $this->client->click($candidate->filter('a')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', '1009');
    }

    public function testTheRunConfigurationShowsModelsAndAStratifiedSample(): void
    {
        $crawler = $this->client->request('GET', '/evaluation/'.self::NEWER);

        $config = $crawler->filter('[data-test=run-config]')->text();
        self::assertStringContainsString('test-model-large', $config);
        self::assertStringContainsString('stratified (approved 7, rejected 3)', $config);
    }

    public function testAnUnfinishedRunSaysHowToFinishIt(): void
    {
        $this->client->request('GET', '/evaluation/'.self::UNFINISHED);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test=unfinished]', '2 of 5');
        self::assertSelectorTextContains('[data-test=unfinished]', '--resume='.self::UNFINISHED);
    }

    public function testAnUnknownRunIsNotFound(): void
    {
        $this->client->request('GET', '/evaluation/20990101-000000-ffffff');

        self::assertResponseStatusCodeSame(404);
    }

    public function testTheDisagreementListShowsTheTextAndBothVerdicts(): void
    {
        $crawler = $this->client->request('GET', '/evaluation/'.self::OLDER);

        $items = $crawler->filter('[data-test=disagreement]');
        self::assertSame(['1007', '1008', '1009'], $items->each(static fn ($item): string => (string) $item->attr('data-answer-id')));
        $falseRejection = $items->eq(0);
        self::assertStringContainsString('Nástupní mzda kolem 30 000 Kč', $falseRejection->filter('.review-text')->text());
        self::assertSame('approved', $falseRejection->filter('[data-test=human-verdict]')->text());
        self::assertSame('rejected', $falseRejection->filter('[data-test=pipeline-verdict]')->text());
        self::assertStringContainsString('False rejection', $falseRejection->text());
        $missed = $items->eq(2);
        self::assertSame('rejected', $missed->filter('[data-test=human-verdict]')->text());
        self::assertStringContainsString('escalated', $missed->filter('[data-test=pipeline-verdict]')->text());
        self::assertStringContainsString('approved', $missed->filter('[data-test=pipeline-verdict]')->text());
    }

    public function testTheDisagreementListFiltersByKind(): void
    {
        $crawler = $this->client->request('GET', '/evaluation/'.self::OLDER.'?kind=missed_violation');

        self::assertResponseIsSuccessful();
        self::assertSame(['1009'], $crawler->filter('[data-test=disagreement]')->each(static fn ($item): string => (string) $item->attr('data-answer-id')));

        $this->client->request('GET', '/evaluation/'.self::OLDER.'?kind=bogus');
        self::assertResponseStatusCodeSame(404);
    }

    public function testADisagreementOpensItsTraceOnTheModerationTimeline(): void
    {
        $crawler = $this->client->request('GET', '/evaluation/'.self::OLDER);
        $crawler = $this->client->click($crawler->filter('[data-answer-id="1007"] a[data-test=trace-link]')->link());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test=human-verdict]', 'approved');
        self::assertSelectorTextContains('[data-test=input] .review-text', 'Nástupní mzda kolem 30 000 Kč');
        self::assertSelectorTextContains('[data-stage=guardrail] .badge', 'clean');
        self::assertSelectorTextContains('[data-stage=rule_7] .badge', 'violated');
        self::assertSelectorTextContains('[data-stage=rule_7] blockquote', '30 000 Kč');
        self::assertCount(11, $crawler->filter('.stage-card[data-stage^=rule_]'));
        self::assertSelectorTextContains('[data-test=verdict]', 'rejected');
        self::assertSelectorTextContains('[data-test=verdict]', 'agents');
        self::assertSelectorTextContains('[data-test=verdict]', 'rule_7');
    }

    public function testAnEscalatedDisagreementShowsTheRunWaitingForAHuman(): void
    {
        $crawler = $this->client->request('GET', '/evaluation/'.self::OLDER.'/examples/1009');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test=stop]', 'Waiting for human');
        self::assertSelectorTextContains('[data-test=escalation]', 'borderline finding');
        self::assertSelectorTextContains('[data-test=escalation]', 'provisional decision approved');
        self::assertCount(0, $crawler->filter('[data-test=resolve-link]'), 'an evaluation run has nothing to resolve');
    }

    public function testASuspiciousEscalationShowsNoProvisionalDecisionEvenFromAnOlderReport(): void
    {
        // Reports written before the fix recorded "rejected" as the provisional decision of a suspicious escalation.
        $path = self::getContainer()->getParameter('app.evaluation.reports_dir').'/'.self::OLDER.'/report.json';
        \assert(\is_string($path));
        $report = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
        foreach ($report['rows'] as &$row) {
            if ('1010' === $row['answerId']) {
                $row = [...$row, 'pipelineDecision' => 'rejected', 'escalationReason' => 'guardrail_suspicious', 'borderlineRules' => []];
            }
        }
        unset($row);
        file_put_contents($path, json_encode($report, \JSON_THROW_ON_ERROR));

        $crawler = $this->client->request('GET', '/evaluation/'.self::OLDER.'/examples/1010');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test=pipeline-verdict]', 'no provisional decision');
        self::assertSelectorTextContains('[data-test=escalation]', 'no provisional decision');
        $this->client->request('GET', '/evaluation/'.self::OLDER.'?disagreement=false_rejection');
        self::assertSelectorNotExists('[data-test=disagreement][data-answer-id="1010"]');
    }

    public function testAnUnknownExampleIsNotFound(): void
    {
        $this->client->request('GET', '/evaluation/'.self::OLDER.'/examples/9999');

        self::assertResponseStatusCodeSame(404);
    }

    public function testTheRunListExplainsHowToStartWhenThereAreNoRuns(): void
    {
        $reportsDir = self::getContainer()->getParameter('app.evaluation.reports_dir');
        \assert(\is_string($reportsDir));
        (new Filesystem())->remove($reportsDir);

        $this->client->request('GET', '/evaluation');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test=empty]', 'app:evaluate');
    }
}
