<?php

declare(strict_types=1);

namespace App\Evaluation;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Encoder\DecoderInterface;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Evaluation run reports on disk, one directory per run under a git-ignored directory in `var/`:
 * config.json (snapshot taken at the start), rows.jsonl (appended as each example finishes, so an
 * interrupted run can resume) and report.json (config, metrics and rows, rewritten at the end).
 */
final readonly class ReportStore
{
    private const string CONFIG = 'config.json';
    private const string ROWS = 'rows.jsonl';
    private const string REPORT = 'report.json';

    public function __construct(
        #[Autowire(param: 'app.evaluation.reports_dir')]
        private string $reportsDir,
        private SerializerInterface $serializer,
        private DecoderInterface $decoder,
        private Filesystem $filesystem,
    ) {
    }

    public function create(RunConfig $config): string
    {
        $directory = $this->directory($config->runId);
        if ($this->filesystem->exists($directory)) {
            throw new EvaluationException(\sprintf('Evaluation run "%s" already exists.', $config->runId));
        }
        $this->filesystem->dumpFile($directory.'/'.self::CONFIG, $this->serializer->serialize($config->toArray(), 'json', [JsonEncode::OPTIONS => \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES]));
        $this->filesystem->touch($directory.'/'.self::ROWS);

        return $directory;
    }

    /**
     * @throws EvaluationException when the run is unknown or its config.json is unreadable
     */
    public function config(string $runId): RunConfig
    {
        $path = $this->directory($runId).'/'.self::CONFIG;
        if (!is_file($path)) {
            throw new EvaluationException(\sprintf('Unknown evaluation run "%s" (no %s in %s).', $runId, self::CONFIG, $this->reportsDir));
        }

        return RunConfig::fromArray($this->decodeFile($path));
    }

    public function appendRow(string $runId, EvaluationRow $row): void
    {
        $this->filesystem->appendToFile($this->directory($runId).'/'.self::ROWS, $this->serializer->serialize($row, 'json', [JsonEncode::OPTIONS => \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION])."\n");
    }

    /**
     * Rows written so far. A line cut short by an interruption is skipped, so its example runs again.
     *
     * @return list<EvaluationRow>
     */
    public function rows(string $runId): array
    {
        $rows = [];
        foreach (explode("\n", $this->filesystem->readFile($this->directory($runId).'/'.self::ROWS)) as $line) {
            if ('' === trim($line) || !json_validate($line)) {
                continue;
            }
            $rows[] = $this->serializer->deserialize($line, EvaluationRow::class, 'json');
        }

        return $rows;
    }

    public function writeReport(EvaluationReport $report): void
    {
        $this->filesystem->dumpFile($report->directory.'/'.self::REPORT, $this->serializer->serialize(
            ['config' => $report->config->toArray(), 'models' => $report->models, 'metrics' => $report->metrics, 'correctionCandidates' => $report->correctionCandidates, 'cost' => $report->cost, 'latency' => $report->latency, 'rows' => $report->rows],
            'json',
            [JsonEncode::OPTIONS => \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION, AbstractObjectNormalizer::SKIP_NULL_VALUES => false],
        ));
    }

    /**
     * A finished run's report.json, decoded, by run id, run directory or path to the file.
     *
     * @return array<string, mixed>
     *
     * @throws EvaluationException when there is no such report
     */
    public function report(string $runIdOrPath): array
    {
        $path = match (true) {
            is_file($runIdOrPath) => $runIdOrPath,
            is_dir($runIdOrPath) => $runIdOrPath.'/'.self::REPORT,
            1 === preg_match('/^[\w-]+$/', $runIdOrPath) => $this->directory($runIdOrPath).'/'.self::REPORT,
            default => $runIdOrPath,
        };
        if (!is_file($path)) {
            throw new EvaluationException(\sprintf('No evaluation report for "%s" (looked for %s). Pass a run id from %s, a run directory or a report.json.', $runIdOrPath, $path, $this->reportsDir));
        }

        return $this->decodeFile($path);
    }

    public function directory(string $runId): string
    {
        if (1 !== preg_match('/^[\w-]+$/', $runId)) {
            throw new EvaluationException(\sprintf('Invalid evaluation run id "%s".', $runId));
        }

        return $this->reportsDir.'/'.$runId;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws EvaluationException when the file is not a JSON object
     */
    private function decodeFile(string $path): array
    {
        try {
            $data = $this->decoder->decode($this->filesystem->readFile($path), JsonEncoder::FORMAT);
        } catch (NotEncodableValueException $e) {
            throw new EvaluationException(\sprintf('%s is not valid JSON: %s', $path, $e->getMessage()), previous: $e);
        }
        if (!\is_array($data)) {
            throw new EvaluationException(\sprintf('%s does not hold a JSON object.', $path));
        }

        /** @var array<string, mixed> */
        return $data;
    }
}
