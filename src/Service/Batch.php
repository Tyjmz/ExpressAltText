<?php
namespace ExpressAltText\Service;

use ExpressAltText\Job\GenerateAltText;

/**
 * Runs and drafts: everything that reads or writes the module's two tables.
 *
 * Only one run can be active (running or paused) at a time. Each image has at
 * most one draft row, which is reused when the image is sent back.
 */
class Batch
{
    const RUNS = 'express_alt_text_run';
    const DRAFTS = 'express_alt_text_draft';

    /** Waits, in seconds, when a provider gives no reset time. */
    const BACKOFF = [900, 3600, 21600];

    private $connection;
    private $dispatcher;

    public function __construct($connection, $dispatcher)
    {
        $this->connection = $connection;
        $this->dispatcher = $dispatcher;
    }

    public static function createTables($connection): void
    {
        $connection->executeStatement('CREATE TABLE IF NOT EXISTS ' . self::RUNS . ' (
            id INT AUTO_INCREMENT NOT NULL,
            owner_id INT DEFAULT NULL,
            status VARCHAR(20) NOT NULL,
            provider VARCHAR(20) NOT NULL,
            model VARCHAR(190) NOT NULL,
            options LONGTEXT NOT NULL,
            reason LONGTEXT DEFAULT NULL,
            resume_at DATETIME DEFAULT NULL,
            backoff INT NOT NULL DEFAULT 0,
            token_cap BIGINT NOT NULL DEFAULT 0,
            token_step BIGINT NOT NULL DEFAULT 0,
            tokens_in BIGINT NOT NULL DEFAULT 0,
            tokens_out BIGINT NOT NULL DEFAULT 0,
            created DATETIME NOT NULL,
            modified DATETIME NOT NULL,
            INDEX status (status),
            PRIMARY KEY (id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
        $connection->executeStatement('CREATE TABLE IF NOT EXISTS ' . self::DRAFTS . ' (
            id INT AUTO_INCREMENT NOT NULL,
            media_id INT NOT NULL,
            run_id INT DEFAULT NULL,
            status VARCHAR(20) NOT NULL,
            position INT NOT NULL DEFAULT 0,
            draft_text LONGTEXT DEFAULT NULL,
            decorative TINYINT(1) NOT NULL DEFAULT 0,
            original_alt LONGTEXT DEFAULT NULL,
            rejected_text LONGTEXT DEFAULT NULL,
            note LONGTEXT DEFAULT NULL,
            attempts INT NOT NULL DEFAULT 0,
            error LONGTEXT DEFAULT NULL,
            modified DATETIME NOT NULL,
            UNIQUE INDEX media_id (media_id),
            INDEX run_status (run_id, status, position),
            INDEX status (status),
            PRIMARY KEY (id),
            CONSTRAINT FK_express_alt_text_draft_media FOREIGN KEY (media_id)
                REFERENCES media (id) ON DELETE CASCADE
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
    }

    public static function dropTables($connection): void
    {
        $connection->executeStatement('DROP TABLE IF EXISTS ' . self::DRAFTS);
        $connection->executeStatement('DROP TABLE IF EXISTS ' . self::RUNS);
    }

    private static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    // Runs

    public function run(int $id): ?array
    {
        $run = $this->connection->fetchAssociative('SELECT * FROM ' . self::RUNS . ' WHERE id = ?', [$id]);
        if (!$run) {
            return null;
        }
        $run['options'] = json_decode($run['options'], true) ?: [];
        return $run;
    }

    public function activeRun(): ?array
    {
        $id = $this->connection->fetchOne(
            'SELECT id FROM ' . self::RUNS . " WHERE status IN ('running', 'paused') ORDER BY id DESC LIMIT 1"
        );
        return $id ? $this->run((int) $id) : null;
    }

    public function latestRun(): ?array
    {
        $id = $this->connection->fetchOne('SELECT id FROM ' . self::RUNS . ' ORDER BY id DESC LIMIT 1');
        return $id ? $this->run((int) $id) : null;
    }

    public function runCounts(int $runId): array
    {
        $counts = ['queued' => 0, 'ready' => 0, 'failed' => 0, 'approved' => 0, 'discarded' => 0];
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT status, COUNT(*) FROM ' . self::DRAFTS . ' WHERE run_id = ? GROUP BY status', [$runId]
        );
        foreach ($rows as $status => $count) {
            $counts[$status] = (int) $count;
        }
        // Drafts leave the run when they are sent back or redone, so the
        // totals come from the run itself. Runs from before 1.3.2 lack them.
        $options = $this->run($runId)['options'] ?? [];
        $counts['total'] = $options['total'] ?? array_sum($counts);
        $counts['done'] = $counts['total'] - $counts['queued'];
        return ($options['result'] ?? []) + $counts;
    }

    /** Keep the totals of a run that is ending, whatever happens to its drafts later. */
    public function saveResult(int $runId): void
    {
        $run = $this->run($runId);
        if ($run && in_array($run['status'], ['completed', 'cancelled'], true) && !isset($run['options']['result'])) {
            $counts = $this->runCounts($runId);
            $run['options']['result'] = array_intersect_key($counts, ['total' => 0, 'done' => 0, 'failed' => 0]);
            $this->connection->update(self::RUNS, ['options' => json_encode($run['options'])], ['id' => $runId]);
        }
    }

    /**
     * Pick the images for a run, newest first. Returned images always lead.
     *
     * @param string $scope missing, returned or ids
     */
    public function pickMedia(string $scope, array $ids, bool $includePrivate, int $limit): array
    {
        $public = $includePrivate ? '' : ' AND r.is_public = 1 AND ir.is_public = 1';
        $from = ' FROM media m JOIN resource r ON r.id = m.id JOIN resource ir ON ir.id = m.item_id'
            . ' LEFT JOIN ' . self::DRAFTS . " d ON d.media_id = m.id WHERE m.media_type LIKE 'image/%'" . $public;
        if ($scope === 'ids') {
            $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids)))), 0, 1000);
            if (!$ids) {
                return [];
            }
            $marks = implode(',', array_fill(0, count($ids), '?'));
            return array_slice(array_map('intval', $this->connection->fetchFirstColumn(
                'SELECT m.id' . $from . ' AND m.id IN (' . $marks . ') ORDER BY m.id DESC', $ids
            )), 0, $limit);
        }
        $limit = max(1, $limit);
        $picked = $this->connection->fetchFirstColumn(
            'SELECT m.id' . $from . " AND d.status = 'returned' ORDER BY d.modified LIMIT " . $limit
        );
        if ($scope === 'missing' && count($picked) < $limit) {
            // Images that already have an open, failed or discarded draft are left alone.
            $picked = array_merge($picked, $this->connection->fetchFirstColumn(
                'SELECT m.id' . $from . " AND (m.alt_text IS NULL OR TRIM(m.alt_text) = '')"
                . " AND (d.id IS NULL OR d.status = 'approved') ORDER BY m.id DESC LIMIT " . ($limit - count($picked))
            ));
        }
        return array_map('intval', $picked);
    }

    /** Create a run and start its job. Returns null when another run is active. */
    public function start(array $mediaIds, ?int $ownerId, string $provider, string $model, array $options, int $tokenCap): ?int
    {
        if (!$this->lock('start', 5)) {
            return null;
        }
        try {
            if ($this->activeRun()) {
                return null;
            }
            $this->connection->beginTransaction();
            try {
                $now = self::now();
                $this->connection->insert(self::RUNS, [
                    'owner_id' => $ownerId, 'status' => 'running', 'provider' => $provider, 'model' => $model,
                    'options' => json_encode($options + ['total' => count($mediaIds)]),
                    'token_cap' => $tokenCap, 'token_step' => $tokenCap,
                    'created' => $now, 'modified' => $now,
                ]);
                $runId = (int) $this->connection->lastInsertId();
                $position = 0;
                foreach ($mediaIds as $mediaId) {
                    // A returned draft keeps its note and rejected text for the AI.
                    $this->connection->executeStatement(
                        'INSERT INTO ' . self::DRAFTS . ' (media_id, run_id, status, position, modified)'
                        . " VALUES (?, ?, 'queued', ?, ?) ON DUPLICATE KEY UPDATE"
                        . " note = IF(status = 'returned', note, NULL),"
                        . " rejected_text = IF(status = 'returned', rejected_text, NULL),"
                        . ' draft_text = NULL, decorative = 0, attempts = 0, error = NULL,'
                        . " run_id = VALUES(run_id), status = 'queued', position = VALUES(position), modified = VALUES(modified)",
                        [$mediaId, $runId, ++$position, $now]
                    );
                }
                $this->connection->commit();
            } catch (\Throwable $e) {
                $this->connection->rollBack();
                throw $e;
            }
        } finally {
            $this->unlock('start');
        }
        $this->dispatcher->dispatch(GenerateAltText::class, ['run_id' => $runId]);
        return $runId;
    }

    /** Pause a running run. With no resume time, a person has to press Resume. */
    public function pause(int $runId, string $reason, ?int $resumeAt = null): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . self::RUNS . " SET status = 'paused', reason = ?, resume_at = ?, modified = ?"
            . " WHERE id = ? AND status = 'running'",
            [$reason, $resumeAt === null ? null : gmdate('Y-m-d H:i:s', $resumeAt), self::now(), $runId]
        );
    }

    /** Pause and try again later, waiting longer each time. */
    public function pauseWithBackoff(int $runId, string $reason): void
    {
        $step = (int) $this->connection->fetchOne('SELECT backoff FROM ' . self::RUNS . ' WHERE id = ?', [$runId]);
        $this->connection->executeStatement(
            'UPDATE ' . self::RUNS . ' SET backoff = backoff + 1 WHERE id = ?', [$runId]
        );
        $this->pause($runId, $reason, time() + self::BACKOFF[min($step, count(self::BACKOFF) - 1)]);
    }

    public function setModel(int $runId, string $provider, string $model): void
    {
        $this->connection->update(self::RUNS, ['provider' => $provider, 'model' => $model], ['id' => $runId]);
    }

    /** Resume a paused run now. $dueOnly limits it to runs whose wait is over. */
    public function resume(int $runId, bool $dueOnly = false, $strategy = null): bool
    {
        $changed = $this->connection->executeStatement(
            'UPDATE ' . self::RUNS . " SET status = 'running', reason = NULL, resume_at = NULL, modified = ?,"
            // Pressing Resume at the token limit allows the same amount again.
            . ' token_cap = IF(token_step > 0 AND tokens_in + tokens_out >= token_cap,'
            . ' tokens_in + tokens_out + token_step, token_cap)'
            . " WHERE id = ? AND status = 'paused'"
            . ($dueOnly ? ' AND resume_at IS NOT NULL AND resume_at <= UTC_TIMESTAMP()' : ''),
            [self::now(), $runId]
        );
        if ($changed) {
            $this->dispatcher->dispatch(GenerateAltText::class, ['run_id' => $runId], $strategy);
        }
        return (bool) $changed;
    }

    /**
     * Continue the active run if its wait is over, or if its job died.
     * Safe to call often: from the page, the Cron module or the script.
     */
    public function resumeIfDue($strategy = null): bool
    {
        $run = $this->activeRun();
        if (!$run) {
            return false;
        }
        $runId = (int) $run['id'];
        if ($run['status'] === 'paused') {
            return $this->resume($runId, true, $strategy);
        }
        // Running, but no job holds the lock: the server restarted or PHP crashed.
        $claimed = $this->connection->fetchOne('SELECT IS_FREE_LOCK(?)', [$this->lockName('run-' . $runId)])
            && $this->connection->executeStatement(
                'UPDATE ' . self::RUNS . " SET modified = ? WHERE id = ? AND status = 'running'"
                . ' AND modified < UTC_TIMESTAMP() - INTERVAL 5 MINUTE',
                [self::now(), $runId]
            );
        if ($claimed) {
            $this->dispatcher->dispatch(GenerateAltText::class, ['run_id' => $runId], $strategy);
        }
        return (bool) $claimed;
    }

    public function cancel(int $runId): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . self::RUNS . " SET status = 'cancelled', reason = NULL, resume_at = NULL, modified = ?"
            . " WHERE id = ? AND status IN ('running', 'paused')",
            [self::now(), $runId]
        );
        $this->saveResult($runId);
        $this->releaseQueued($runId);
    }

    /** Images not reached go back to where they came from. */
    public function releaseQueued(int $runId): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . self::DRAFTS . " SET status = 'returned', run_id = NULL"
            . " WHERE run_id = ? AND status = 'queued' AND (rejected_text IS NOT NULL OR note IS NOT NULL)",
            [$runId]
        );
        $this->connection->executeStatement(
            'DELETE FROM ' . self::DRAFTS . " WHERE run_id = ? AND status = 'queued'", [$runId]
        );
    }

    public function complete(int $runId): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . self::RUNS . " SET status = 'completed', modified = ? WHERE id = ? AND status = 'running'",
            [self::now(), $runId]
        );
        $this->saveResult($runId);
    }

    // Locks are held by the database connection, so a crashed job frees its own.

    private function lockName(string $name): string
    {
        return 'eat-' . substr(sha1((string) $this->connection->getDatabase()), 0, 12) . '-' . $name;
    }

    public function lock(string $name, int $wait = 0): bool
    {
        return (bool) $this->connection->fetchOne('SELECT GET_LOCK(?, ?)', [$this->lockName($name), $wait]);
    }

    public function unlock(string $name): void
    {
        $this->connection->fetchOne('SELECT RELEASE_LOCK(?)', [$this->lockName($name)]);
    }

    // Drafts

    public function nextQueued(int $runId): ?array
    {
        return $this->connection->fetchAssociative(
            'SELECT d.*, m.alt_text, m.item_id, m.storage_id, m.extension, m.media_type, m.has_original,'
            . ' m.has_thumbnails, m.size, r.is_public AND ir.is_public AS is_public'
            . ' FROM ' . self::DRAFTS . ' d JOIN media m ON m.id = d.media_id'
            . ' JOIN resource r ON r.id = m.id JOIN resource ir ON ir.id = m.item_id'
            . " WHERE d.run_id = ? AND d.status = 'queued' ORDER BY d.position LIMIT 1",
            [$runId]
        ) ?: null;
    }

    public function saveDraft(array $draft, string $text, bool $decorative, int $tokensIn, int $tokensOut): void
    {
        // The tokens were spent even if the run was cancelled meanwhile.
        $this->connection->executeStatement(
            'UPDATE ' . self::RUNS . ' SET tokens_in = tokens_in + ?, tokens_out = tokens_out + ?,'
            . ' backoff = 0, modified = ? WHERE id = ?',
            [$tokensIn, $tokensOut, self::now(), $draft['run_id']]
        );
        $this->connection->executeStatement(
            'UPDATE ' . self::DRAFTS . " SET status = 'ready', draft_text = ?, decorative = ?, original_alt = ?,"
            . " error = NULL, modified = ? WHERE id = ? AND run_id = ? AND status = 'queued'",
            [$text, (int) $decorative, (string) $draft['alt_text'], self::now(), $draft['id'], $draft['run_id']]
        );
    }

    /** Close a queued draft without text. */
    public function closeQueued(array $draft, string $status, string $error): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . self::DRAFTS . ' SET status = ?, error = ?, original_alt = ?, modified = ?'
            . " WHERE id = ? AND run_id = ? AND status = 'queued'",
            [$status, $error, (string) $draft['alt_text'], self::now(), $draft['id'], $draft['run_id']]
        );
    }

    /** Count a failed try and return how many there have been. */
    public function addAttempt(array $draft): int
    {
        $this->connection->executeStatement(
            'UPDATE ' . self::DRAFTS . ' SET attempts = attempts + 1 WHERE id = ?', [$draft['id']]
        );
        return (int) $draft['attempts'] + 1;
    }

    public function moveToEnd(array $draft): void
    {
        $last = (int) $this->connection->fetchOne(
            'SELECT MAX(position) FROM ' . self::DRAFTS . ' WHERE run_id = ?', [$draft['run_id']]
        );
        $this->connection->update(self::DRAFTS, ['position' => $last + 1], ['id' => $draft['id']]);
    }

    public function draft(int $id): ?array
    {
        return $this->connection->fetchAssociative('SELECT * FROM ' . self::DRAFTS . ' WHERE id = ?', [$id]) ?: null;
    }

    public function drafts(string $status, int $page, int $perPage): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM ' . self::DRAFTS . ' WHERE status = ? ORDER BY id LIMIT '
            . $perPage . ' OFFSET ' . (($page - 1) * $perPage),
            [$status]
        );
    }

    public function draftCounts(): array
    {
        $counts = array_map('intval', $this->connection->fetchAllKeyValue(
            'SELECT status, COUNT(*) FROM ' . self::DRAFTS . ' GROUP BY status'
        ));
        return $counts + ['ready' => 0, 'returned' => 0, 'failed' => 0, 'discarded' => 0];
    }

    public function missingCount(): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM media m LEFT JOIN ' . self::DRAFTS . ' d ON d.media_id = m.id'
            . " WHERE m.media_type LIKE 'image/%' AND (m.alt_text IS NULL OR TRIM(m.alt_text) = '')"
            . " AND (d.id IS NULL OR d.status = 'approved')"
        );
    }

    /** Send a draft back for the next run. */
    public function sendBack(array $draft, string $note): bool
    {
        return (bool) $this->connection->executeStatement(
            'UPDATE ' . self::DRAFTS . " SET status = 'returned', run_id = NULL, note = ?,"
            . ' rejected_text = COALESCE(draft_text, rejected_text), draft_text = NULL, error = NULL, modified = ?'
            . ' WHERE id = ? AND status = ?',
            [$note !== '' ? $note : null, self::now(), $draft['id'], $draft['status']]
        );
    }

    public function setStatus(array $draft, string $status, ?string $text = null): bool
    {
        return (bool) $this->connection->executeStatement(
            'UPDATE ' . self::DRAFTS . ' SET status = ?, draft_text = COALESCE(?, draft_text), modified = ?'
            . ' WHERE id = ? AND status = ?',
            [$status, $text, self::now(), $draft['id'], $draft['status']]
        );
    }

    // Bulk decisions cover the drafts that were there when the page was loaded.

    /** How many drafts that is, and how many would replace existing alt text. */
    public function bulkCounts(string $status, string $asOf): array
    {
        $row = $this->connection->fetchAssociative(
            "SELECT COUNT(*) AS total, COALESCE(SUM(TRIM(COALESCE(original_alt, '')) <> ''), 0) AS replacing FROM "
            . self::DRAFTS . ' WHERE status = ? AND modified <= ?', [$status, $asOf]
        );
        return array_map('intval', $row);
    }

    /** The drafts to approve, each with the image's current alt text. Empty drafts are left out. */
    public function bulkDrafts(string $asOf): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT d.*, m.alt_text FROM ' . self::DRAFTS . ' d JOIN media m ON m.id = d.media_id'
            . " WHERE d.status = 'ready' AND d.modified <= ? AND TRIM(COALESCE(d.draft_text, '')) <> '' ORDER BY d.id",
            [$asOf]
        );
    }

    public function bulkSendBack(string $status, string $asOf, string $note): int
    {
        // A failed image was never redone, so it keeps its earlier note.
        return (int) $this->connection->executeStatement(
            'UPDATE ' . self::DRAFTS . " SET status = 'returned', run_id = NULL, note = COALESCE(?, "
            . ($status === 'failed' ? 'note' : 'NULL') . '),'
            . ' rejected_text = COALESCE(draft_text, rejected_text), draft_text = NULL, error = NULL, modified = ?'
            . ' WHERE status = ? AND modified <= ?',
            [$note !== '' ? $note : null, self::now(), $status, $asOf]
        );
    }

    public function bulkDiscard(string $status, string $asOf): int
    {
        return (int) $this->connection->executeStatement(
            'UPDATE ' . self::DRAFTS . " SET status = 'discarded', modified = ? WHERE status = ? AND modified <= ?",
            [self::now(), $status, $asOf]
        );
    }

    /** Remember that a person has now seen newer alt text for this image. */
    public function setOriginalAlt(int $draftId, string $alt): void
    {
        $this->connection->update(self::DRAFTS, ['original_alt' => $alt], ['id' => $draftId]);
    }
}
