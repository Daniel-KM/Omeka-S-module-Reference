<?php declare(strict_types=1);

namespace Reference\Stdlib;

use Doctrine\DBAL\Connection;
use Omeka\Job\Dispatcher;
use Reference\Job\RebuildCache;

/**
 * Keep the references that are slow to compute, for example on a big base.
 *
 * Only the results that took more than a fraction of second are kept, so a
 * small base is always up to date. An outdated result is still returned while a
 * job rebuilds it, so a visitor never waits for the computation, except on the
 * first display. When a resource is saved, the results are marked as outdated,
 * so they are rebuilt at their next display.
 */
class ResultsCache
{
    const PUBLIC = 'public';

    const VIEW_ALL = 'view-all';

    /**
     * Default lifetime of a result, in seconds.
     */
    const LIFETIME = 86400;

    /**
     * Minimum duration of the computation to keep a result, in seconds.
     *
     * A block or a page computes several results (count, list, initials), so
     * each one may be short while the whole is slow.
     */
    const MIN_DURATION = 0.2;

    /**
     * Duration after which a job that is still running is considered dead.
     *
     * Without the module JobQueue, a job killed by the server keeps the status
     * "in progress", so its result is never rebuilt without this delay.
     */
    const JOB_TIMEOUT = 86400;

    /**
     * Delay after which a missing result is computed when its job is waiting.
     *
     * With the module JobQueue, the queue may not be processed, so the message
     * of a pending result would be displayed forever.
     */
    const WAIT_DELAY = 600;

    /**
     * Age of the results removed when a result is written, in seconds.
     *
     * The results that are still used are refreshed, so the other ones, for
     * example the ones of a modified block, are removed after a week.
     */
    const PURGE_AGE = 604800;

    /**
     * @var \Doctrine\DBAL\Connection
     */
    protected $connection;

    /**
     * @var \Omeka\Job\Dispatcher
     */
    protected $dispatcher;

    /**
     * Lifetime of a result, in seconds, or 0 to disable the cache.
     *
     * @var int
     */
    protected $lifetime;

    /**
     * Minimum duration of the computation to keep a result, in seconds.
     *
     * @var float
     */
    protected $minDuration;

    /**
     * Compute the outdated results instead of dispatching a job.
     *
     * @var bool
     */
    protected $refresh = false;

    public function __construct(
        Connection $connection,
        Dispatcher $dispatcher,
        int $lifetime = self::LIFETIME,
        float $minDuration = self::MIN_DURATION
    ) {
        $this->connection = $connection;
        $this->dispatcher = $dispatcher;
        $this->lifetime = max(0, $lifetime);
        $this->minDuration = $minDuration;
    }

    /**
     * Get a result from the cache, or compute it.
     *
     * @param string $method The method of the references: "list", "initials",
     * "count" or "countResources".
     * @param array $args The metadata, the query and the options.
     * @param string $visibility "public" or "view-all".
     * @param bool $defer When a missing result is probably slow, because other
     * results of the same fields are slow, prepare it in a job instead of
     * computing it.
     * @throws PendingResultsException When the result is prepared in a job.
     */
    public function get(string $method, array $args, string $visibility, callable $compute, bool $defer = false): array
    {
        if (!$this->lifetime) {
            return $compute();
        }

        $key = $this->key($method, $args, $visibility);
        $args = ['method' => $method, 'visibility' => $visibility] + $args;
        $row = $this->read($key);

        // A result prepared in a job is stored as null.
        if ($row && $row['data'] === null && !$this->refresh) {
            if (!$defer) {
                return $compute();
            }
            if (!$this->isWaitingTooLong($row)) {
                if (!$this->isRebuilding($row)) {
                    // The job ended without result, so it is dispatched again.
                    $this->rebuild($key, $row['job_id']);
                }
                throw new PendingResultsException();
            }
            // The job did not start, so the result is computed and kept here.
            $data = $compute();
            $this->write($key, $args, $data);
            return $data;
        }

        $isOutdated = $row && $row['created'] < time() - $this->lifetime;
        if ($row && ($row['data'] === null || ($isOutdated && $this->refresh))) {
            $row = null;
        }
        if ($row) {
            // Other requests use the outdated result during the rebuild.
            if ($isOutdated && !$this->isRebuilding($row)) {
                $this->rebuild($key, $row['job_id']);
            }
            return $row['data'];
        }

        if ($defer && !$this->refresh && $this->isSlowGroup($this->group($args))) {
            // Only the request that registers the result dispatches the job.
            if ($this->writePending($key, $args)) {
                $this->rebuild($key, null);
            }
            throw new PendingResultsException();
        }

        $start = microtime(true);
        $data = $compute();
        if (microtime(true) - $start >= $this->minDuration) {
            $this->write($key, $args, $data);
        }
        return $data;
    }

    /**
     * Compute the outdated results directly, for example in a job.
     */
    public function setRefresh(bool $refresh): self
    {
        $this->refresh = $refresh;
        return $this;
    }

    public function key(string $method, array $args, string $visibility): string
    {
        return md5((string) json_encode([$method, $visibility, $args]));
    }

    /**
     * Get the group of a result: the same fields and query, whatever options.
     *
     * @param array $args The method, the visibility, the metadata, the query
     * and the options.
     */
    public function group(array $args): string
    {
        return md5((string) json_encode([$args['visibility'] ?? null, $args['metadata'] ?? null, $args['query'] ?? null]));
    }

    /**
     * Check if the job that rebuilds a result is waiting or running.
     *
     * The job is followed by its status, so a long queue of jobs, for example
     * with the module JobQueue, does not dispatch the job again.
     */
    protected function isRebuilding(array $row): bool
    {
        if ($row['job_id'] === null) {
            return false;
        }
        // The job is being dispatched by another request.
        if ($row['job_id'] === 0) {
            return true;
        }
        $job = $this->connection
            ->executeQuery('SELECT `status`, `started` FROM `job` WHERE `id` = ?', [$row['job_id']])
            ->fetchAssociative();
        if (!$job || !in_array($job['status'], ['starting', 'in_progress', 'stopping'], true)) {
            return false;
        }
        return strtotime((string) $job['started']) >= time() - self::JOB_TIMEOUT;
    }

    /**
     * Check if the job that prepares a missing result has not started yet.
     */
    protected function isWaitingTooLong(array $row): bool
    {
        if (!$row['job_id']) {
            return false;
        }
        $job = $this->connection
            ->executeQuery('SELECT `status`, `started` FROM `job` WHERE `id` = ?', [$row['job_id']])
            ->fetchAssociative();
        return $job
            && $job['status'] === 'starting'
            && strtotime((string) $job['started']) < time() - self::WAIT_DELAY;
    }

    /**
     * Dispatch the job that rebuilds a result, unless another request does.
     */
    protected function rebuild(string $key, ?int $previousJobId): void
    {
        // Mark the result as being dispatched, only once.
        $claimed = $this->connection->executeStatement(
            'UPDATE `reference_cache` SET `job_id` = 0 WHERE `id` = ? AND `job_id` <=> ?',
            [$key, $previousJobId]
        );
        if (!$claimed) {
            return;
        }
        $job = $this->dispatcher->dispatch(RebuildCache::class, ['keys' => [$key]]);
        $this->connection->update('reference_cache', ['job_id' => $job ? $job->getId() : null], ['id' => $key]);
    }

    /**
     * Check if a result of a group is kept, so its results are slow.
     */
    public function isSlowGroup(string $group): bool
    {
        return (bool) $this->connection
            ->executeQuery("SELECT 1 FROM `reference_cache` WHERE `group_key` = ? AND `data` <> 'null' LIMIT 1", [$group])
            ->fetchOne();
    }

    /**
     * @return array|null The keys "created" (timestamp), "job_id" (the job that
     * rebuilds it), "args" and "data", null when the result is prepared in a
     * job.
     */
    public function read(string $key): ?array
    {
        $row = $this->connection
            ->executeQuery('SELECT `created`, `job_id`, `args`, `data` FROM `reference_cache` WHERE `id` = ?', [$key])
            ->fetchAssociative();
        if (!$row) {
            return null;
        }
        $args = json_decode((string) $row['args'], true);
        $data = json_decode((string) $row['data'], true);
        if (!is_array($args) || (!is_array($data) && $data !== null)) {
            return null;
        }
        // The date is written by php, so it is compared with php.
        return [
            'created' => (int) strtotime((string) $row['created']),
            'job_id' => $row['job_id'] === null ? null : (int) $row['job_id'],
            'args' => $args,
            'data' => $data,
        ];
    }

    public function write(string $key, array $args, array $data): void
    {
        $jsonArgs = json_encode($args);
        $jsonData = json_encode($data);
        if ($jsonArgs === false || $jsonData === false) {
            return;
        }
        $this->connection->executeStatement(
            'DELETE FROM `reference_cache` WHERE `id` = ? OR `created` < ?',
            [$key, date('Y-m-d H:i:s', time() - self::PURGE_AGE)]
        );
        $this->connection->insert('reference_cache', [
            'id' => $key,
            'group_key' => $this->group($args),
            'created' => date('Y-m-d H:i:s'),
            'args' => $jsonArgs,
            'data' => $jsonData,
        ]);
    }

    /**
     * Register a result prepared in a job, unless it is already registered.
     *
     * @return bool True when the result is registered by this request.
     */
    public function writePending(string $key, array $args): bool
    {
        $jsonArgs = json_encode($args);
        if ($jsonArgs === false) {
            return false;
        }
        return (bool) $this->connection->executeStatement(
            "INSERT IGNORE INTO `reference_cache` (`id`, `group_key`, `created`, `args`, `data`) VALUES (?, ?, ?, ?, 'null')",
            [$key, $this->group($args), date('Y-m-d H:i:s'), $jsonArgs]
        );
    }

    public function delete(string $key): void
    {
        $this->connection->delete('reference_cache', ['id' => $key]);
    }

    public function touch(string $key, int $created): void
    {
        $this->connection->update('reference_cache', ['created' => date('Y-m-d H:i:s', $created)], ['id' => $key]);
    }

    /**
     * Mark the results as outdated, so they are rebuilt in background.
     *
     * The date is set just before the lifetime, not earlier: an old result is
     * purged on the next write, so the outdated ones would be missing.
     */
    public function outdate(): void
    {
        if (!$this->lifetime) {
            return;
        }
        $date = date('Y-m-d H:i:s', time() - $this->lifetime - 1);
        $this->connection->executeStatement(
            "UPDATE `reference_cache` SET `created` = ? WHERE `created` > ? AND `data` <> 'null'",
            [$date, $date]
        );
    }

    public function clear(): void
    {
        $this->connection->executeStatement('DELETE FROM `reference_cache`');
    }
}
