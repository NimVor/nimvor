<?php

declare(strict_types=1);

namespace NimVorSite\Repositories;

use NimVorSite\Core\Db;

/**
 * The votes on the questions and answers page. A vote is a question id, yes or no and a time: nothing about who cast it.
 * If the table does not exist yet (a site updated without running the migration), the first vote applies the pending
 * migrations once; if that is not allowed, the vote is not saved and the caller is told.
 */
final class QaFeedback
{
    public function __construct(private readonly Db $db, private readonly string $migrations)
    {
    }

    public function add(string $question, bool $helpful): bool
    {
        $sql = 'INSERT INTO qa_feedback (question, helpful, created_at) VALUES (?, ?, UTC_TIMESTAMP())';
        try {
            $this->db->run($sql, [$question, $helpful ? 1 : 0]);
            return true;
        } catch (\Throwable) {
            try {
                $this->db->migrate($this->migrations);
                $this->db->run($sql, [$question, $helpful ? 1 : 0]);
                return true;
            } catch (\Throwable) {
                return false;
            }
        }
    }

    /** @return list<array{question: string, yes: int, no: int}> the questions that have votes, the most disliked first */
    public function summary(): array
    {
        try {
            $rows = $this->db->all('SELECT question, SUM(helpful = 1) AS yes, SUM(helpful = 0) AS no FROM qa_feedback GROUP BY question ORDER BY no DESC, yes DESC, question');
        } catch (\Throwable) {
            return [];
        }
        return array_map(static fn (array $r): array => ['question' => (string) $r['question'], 'yes' => (int) $r['yes'], 'no' => (int) $r['no']], $rows);
    }
}
