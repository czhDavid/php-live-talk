<?php

declare(strict_types=1);

namespace App\Tests\Evaluation;

use App\Evaluation\Dataset\DatasetException;
use App\Evaluation\Dataset\DatasetLoader;
use App\Moderation\Enum\Decision;
use PHPUnit\Framework\TestCase;

/**
 * The loader reads the team's export format (headerless 6-column CSV) and applies the
 * committed label corrections. Every fixture is synthetic Czech text, never real reviews.
 */
final class DatasetLoaderTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/../Fixtures/evaluation';

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->tempFiles);
        parent::tearDown();
    }

    public function testTheExportIsReadWithMultiLineTextsAndHumanVerdicts(): void
    {
        $dataset = $this->loader()->load(self::FIXTURES.'/answers.csv');

        self::assertCount(10, $dataset->examples);
        $multiLine = $dataset->examples[1];
        self::assertSame('1002', $multiLine->answerId);
        self::assertSame('501', $multiLine->reviewId);
        self::assertSame('18', $multiLine->questionId);
        self::assertSame("Lepší plánování směn.\nMéně přesčasů na konci měsíce.", $multiLine->text);
        self::assertSame(Decision::Approved, $multiLine->humanVerdict);
        self::assertSame('2026-01-05 09:12:00', $multiLine->answeredAt);
        self::assertSame(Decision::Rejected, $dataset->examples[3]->humanVerdict);
        self::assertSame('Pracuje se tu "podle pokynů shora", nikdo nic nevysvětluje, ale tým je fajn.', $dataset->examples[7]->text);
    }

    public function testDuplicateAnswerIdsAreDroppedAndCounted(): void
    {
        $dataset = $this->loader()->load(self::FIXTURES.'/answers.csv');

        self::assertSame(1, $dataset->duplicatesDropped);
        self::assertSame(
            ['1001', '1002', '1003', '1004', '1005', '1006', '1007', '1008', '1009', '1010'],
            array_map(static fn ($example) => $example->answerId, $dataset->examples),
        );
    }

    public function testTheDatasetHashIdentifiesTheFile(): void
    {
        $dataset = $this->loader()->load(self::FIXTURES.'/answers.csv');

        self::assertSame(hash_file('sha256', self::FIXTURES.'/answers.csv'), $dataset->hash);
    }

    public function testLabelCorrectionsOverrideTheHumanVerdictAndNameRules(): void
    {
        $dataset = $this->loader()->load(self::FIXTURES.'/answers.csv', self::FIXTURES.'/label-corrections.csv');

        // 9999 is not in the dataset, so it isn't applied.
        self::assertSame(['1004', '1005', '1006'], $dataset->correctedAnswerIds);
        $byId = array_column(array_map(static fn ($e) => ['id' => $e->answerId, 'e' => $e], $dataset->examples), 'e', 'id');
        self::assertSame(Decision::Approved, $byId['1006']->humanVerdict);
        self::assertSame(Decision::Rejected, $byId['1006']->originalHumanVerdict);
        self::assertSame([], $byId['1006']->labelRules);
        self::assertSame(['rule_1', 'rule_7'], $byId['1004']->labelRules);
        self::assertTrue($byId['1004']->labelCorrected);
        self::assertFalse($byId['1001']->labelCorrected);
        self::assertSame(hash_file('sha256', self::FIXTURES.'/label-corrections.csv'), $dataset->correctionsHash);
    }

    public function testTheCommittedCorrectionsFileParses(): void
    {
        $dataset = $this->loader()->load(self::FIXTURES.'/answers.csv', \dirname(__DIR__, 2).'/eval/label-corrections.csv');

        self::assertSame([], $dataset->correctedAnswerIds);
    }

    public function testWindowsLineBreaksAByteOrderMarkAndAMissingFinalNewlineAreHandled(): void
    {
        $path = $this->tempCsv("\u{FEFF}1,10,17,\"Dobrý kolektiv.\",SHOW_ANSWER,2026-01-01 08:00:00\r\n2,10,18,\"První řádek.\r\nDruhý řádek.\",DISCARDED_NOT_APPROVED,2026-01-01 08:00:00\r\n3,11,17,\"Bez konce řádku.\",SHOW_ANSWER,2026-01-02 08:00:00");

        $examples = $this->loader()->load($path)->examples;

        self::assertSame(['1', '2', '3'], array_map(static fn ($e) => $e->answerId, $examples));
        self::assertSame("První řádek.\nDruhý řádek.", $examples[1]->text);
        self::assertSame(Decision::Rejected, $examples[1]->humanVerdict);
        self::assertSame('2026-01-02 08:00:00', $examples[2]->answeredAt);
    }

    public function testRowNumbersCountRecordsAndLinesAfterWindowsLineBreaks(): void
    {
        $path = $this->tempCsv("1,10,17,\"Víc\r\nřádků\",SHOW_ANSWER,2026-01-01 08:00:00\r\n2,10,18,\"Čeká se.\",WAITING,2026-01-01 08:00:00\r\n");

        $this->expectException(DatasetException::class);
        $this->expectExceptionMessage('row 2 (line 3): unknown status "WAITING"');

        $this->loader()->load($path);
    }

    public function testARowWithTheWrongColumnCountFailsWithItsRowNumber(): void
    {
        $path = $this->tempCsv("1,10,17,\"Dobrý kolektiv.\",SHOW_ANSWER,2026-01-01 08:00:00\n2,10,18,\"Víc\nřádků\",SHOW_ANSWER,2026-01-01 08:00:00\n3,11,17,\"Chybí sloupec.\",SHOW_ANSWER\n");

        $this->expectException(DatasetException::class);
        $this->expectExceptionMessage('row 3 (line 4): expected 6 columns, got 5');

        $this->loader()->load($path);
    }

    public function testAnUnknownStatusFailsWithItsRowNumber(): void
    {
        $path = $this->tempCsv("1,10,17,\"Dobrý kolektiv.\",SHOW_ANSWER,2026-01-01 08:00:00\n2,10,18,\"Čeká se.\",WAITING,2026-01-01 08:00:00\n");

        $this->expectException(DatasetException::class);
        $this->expectExceptionMessage('row 2 (line 2): unknown status "WAITING"');

        $this->loader()->load($path);
    }

    public function testAnUnknownCorrectedVerdictFailsWithItsRowNumber(): void
    {
        $corrections = $this->tempCsv("answer_id,corrected_verdict,rules,reason,decided_on\n1001,maybe,,Unsure.,2026-11-15\n");

        $this->expectException(DatasetException::class);
        $this->expectExceptionMessage('row 2: unknown corrected verdict "maybe"');

        $this->loader()->load(self::FIXTURES.'/answers.csv', $corrections);
    }

    private function tempCsv(string $contents): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'eval');
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return $path;
    }

    private function loader(): DatasetLoader
    {
        return new DatasetLoader();
    }
}
