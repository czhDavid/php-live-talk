<?php

declare(strict_types=1);

namespace App\Evaluation\Report;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Encoder\DecoderInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;

/**
 * Reads the evaluation runs saved under `app.evaluation.reports_dir` for the web pages. Read-only:
 * the runner (ReportStore) is the only writer.
 *
 * Fills a Symfony AI gap: Symfony AI has no evaluation reports to browse.
 */
final readonly class SavedRuns
{
    private const string RUN_ID = '/^[\w-]+$/';

    public function __construct(
        #[Autowire(param: 'app.evaluation.reports_dir')]
        private string $reportsDir,
        private Filesystem $filesystem,
        private DecoderInterface $decoder,
    ) {
    }

    /**
     * Every run with a configuration snapshot, newest first.
     *
     * @return list<SavedRun>
     */
    public function all(): array
    {
        $runs = [];
        foreach (glob($this->reportsDir.'/*/config.json') ?: [] as $config) {
            if (null !== $run = $this->find(basename(\dirname($config)))) {
                $runs[] = $run;
            }
        }
        usort($runs, static fn (SavedRun $a, SavedRun $b): int => [$b->startedAt(), $b->id] <=> [$a->startedAt(), $a->id]);

        return $runs;
    }

    /**
     * A run by id, or null when there is no such run (or the id isn't a valid run id).
     */
    public function find(string $runId): ?SavedRun
    {
        if (1 !== preg_match(self::RUN_ID, $runId)) {
            return null;
        }
        $directory = $this->reportsDir.'/'.$runId;
        $config = $this->readJson($directory.'/config.json');
        if (null === $config) {
            return null;
        }

        return new SavedRun($runId, $config, $this->readJson($directory.'/report.json'), $this->countRows($directory.'/rows.jsonl'));
    }

    /**
     * @return ?array<string, mixed>
     */
    private function readJson(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        try {
            $data = $this->decoder->decode($this->filesystem->readFile($path), JsonEncoder::FORMAT);
        } catch (NotEncodableValueException) {
            return null;
        }

        /** @var ?array<string, mixed> */
        return \is_array($data) ? $data : null;
    }

    private function countRows(string $path): int
    {
        if (!is_file($path)) {
            return 0;
        }

        return \count(array_filter(
            explode("\n", $this->filesystem->readFile($path)),
            static fn (string $line): bool => '' !== trim($line) && json_validate($line),
        ));
    }
}
