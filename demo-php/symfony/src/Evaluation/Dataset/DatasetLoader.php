<?php

declare(strict_types=1);

namespace App\Evaluation\Dataset;

use App\Moderation\Enum\Decision;

/**
 * Loads the human-moderated export and applies the committed label corrections.
 *
 * Part of the evaluation, which fills a Symfony AI gap (no dataset runner, scorer or metrics).
 *
 * The export is CSV with no header row and 6 columns: answer id, review id, question id, answer
 * text (may span several lines inside quotes), final human status, timestamp. `SHOW_ANSWER` is
 * approved and `DISCARDED_NOT_APPROVED` rejected; any other status, or a wrong column count, fails
 * the whole load with the row number. Answer ids are deduplicated (first row wins). Windows line
 * breaks inside texts become "\n", and a UTF-8 byte order mark is skipped.
 *
 * The corrections file has a header row: answer_id, corrected_verdict (approved/rejected), rules
 * (optional, separated by ";", "|" or spaces), reason, decided_on. It holds no review text.
 */
final readonly class DatasetLoader
{
    private const int COLUMNS = 6;

    private const array STATUSES = [
        'SHOW_ANSWER' => Decision::Approved,
        'DISCARDED_NOT_APPROVED' => Decision::Rejected,
    ];

    /**
     * @throws DatasetException when a file is unreadable or a row is malformed
     */
    public function load(string $datasetPath, ?string $correctionsPath = null): Dataset
    {
        $examples = [];
        $duplicates = 0;

        foreach (self::records($datasetPath) as [$row, $line, $fields]) {
            if (self::COLUMNS !== \count($fields)) {
                throw DatasetException::atRow($datasetPath, $row, $line, \sprintf('expected %d columns, got %d.', self::COLUMNS, \count($fields)));
            }
            [$answerId, $reviewId, $questionId, $text, $status, $answeredAt] = array_map(strval(...), $fields);
            $verdict = self::STATUSES[$status] ?? throw DatasetException::atRow($datasetPath, $row, $line, \sprintf('unknown status "%s".', $status));
            if ('' === trim($answerId)) {
                throw DatasetException::atRow($datasetPath, $row, $line, 'missing answer id.');
            }

            if (isset($examples[$answerId])) {
                ++$duplicates;
                continue;
            }
            $examples[$answerId] = new Example($answerId, $reviewId, $questionId, str_replace("\r\n", "\n", $text), $verdict, $verdict, $answeredAt);
        }

        $corrected = [];
        if (null !== $correctionsPath) {
            foreach (self::corrections($correctionsPath) as $answerId => [$verdict, $rules]) {
                $example = $examples[$answerId] ?? null;
                if (null === $example) {
                    continue;
                }
                $examples[$answerId] = new Example(
                    $example->answerId, $example->reviewId, $example->questionId, $example->text,
                    $verdict, $example->originalHumanVerdict, $example->answeredAt, true, $rules,
                );
                $corrected[] = (string) $answerId;
            }
        }

        return new Dataset(
            examples: array_values($examples),
            hash: (string) hash_file('sha256', $datasetPath),
            duplicatesDropped: $duplicates,
            correctedAnswerIds: $corrected,
            correctionsHash: null === $correctionsPath ? null : (string) hash_file('sha256', $correctionsPath),
        );
    }

    /**
     * @return array<string, array{Decision, list<string>}> by answer id
     */
    private static function corrections(string $path): array
    {
        $corrections = [];
        foreach (self::records($path) as [$row, , $fields]) {
            if (1 === $row) {
                continue; // header
            }
            $answerId = trim((string) ($fields[0] ?? ''));
            $verdict = Decision::tryFrom(trim((string) ($fields[1] ?? '')))
                ?? throw DatasetException::atRow($path, $row, null, \sprintf('unknown corrected verdict "%s".', $fields[1] ?? ''));
            if ('' === $answerId) {
                throw DatasetException::atRow($path, $row, null, 'missing answer id.');
            }
            $rules = preg_split('/[\s;|]+/', trim((string) ($fields[2] ?? '')), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
            $corrections[$answerId] = [$verdict, array_map(static fn (string $rule): string => ctype_digit($rule) ? 'rule_'.$rule : $rule, $rules)];
        }

        return $corrections;
    }

    /**
     * CSV records with their 1-based record number and the line they start on (texts can span lines).
     *
     * @return \Generator<array{int, int, list<string|null>}>
     */
    private static function records(string $path): \Generator
    {
        $content = is_file($path) ? file_get_contents($path) : false;
        if (false === $content || false === $handle = fopen($path, 'r')) {
            throw DatasetException::unreadable($path);
        }

        try {
            $row = 0;
            $line = 1;
            $offset = str_starts_with($content, "\u{FEFF}") ? 3 : 0; // UTF-8 byte order mark (spreadsheet exports)
            fseek($handle, $offset);
            while (false !== $fields = fgetcsv($handle, null, ',', '"', '')) {
                $start = $offset;
                $offset = (int) ftell($handle);
                if ([null] === $fields) {
                    $line += substr_count($content, "\n", $start, $offset - $start);
                    continue; // blank line
                }

                yield [++$row, $line, $fields];
                $line += substr_count($content, "\n", $start, $offset - $start);
            }
        } finally {
            fclose($handle);
        }
    }
}
