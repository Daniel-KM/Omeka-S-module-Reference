<?php declare(strict_types=1);

namespace Reference\Stdlib;

use Doctrine\DBAL\Connection;
use Omeka\Job\Dispatcher;
use Reference\Job\RebuildCache;

/**
 * Keep the references that are slow to compute, for example on a big base.
 *
 * Only the results that took more than one second are kept, so a small base is
 * always up to date. An outdated result is still returned while a job rebuilds
 * it, so a visitor never waits for the computation, except on the first
 * display. Nothing is removed when a resource is saved, so a result may be
 * outdated until the end of its lifetime, one day by default.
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
     */
    const MIN_DURATION = 1.0;

    /**
     * Delay during which an outdated result is used while it is rebuilt.
     */
    const REBUILD_DELAY = 600;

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
     * Compute the outdated results instead of dispatching a job.
     *
     * @var bool
     */
    protected $refresh = false;

    public function __construct(Connection $connection, Dispatcher $dispatcher, int $lifetime = self::LIFETIME)
    {
        $this->connection = $connection;
        $this->dispatcher = $dispatcher;
        $this->lifetime = max(0, $lifetime);
    }

    /**
     * Get a result from the cache, or compute it.
     *
     * @param string $method The method of the references: "list", "initials",
     * "count" or "countResources".
     * @param array $args The metadata, the query and the options.
     * @param string $visibility "public" or "view-all".
     */
    public function get(string $method, array $args, string $visibility, callable $compute): array
    {
        if (!$this->lifetime) {
            return $compute();
        }

        $key = $this->key($method, $args, $visibility);
        $row = $this->read($key);
        if ($row && $this->refresh && $row['created'] < time() - $this->lifetime) {
            $row = null;
        }
        if ($row) {
            if ($row['created'] < time() - $this->lifetime) {
                // Other requests use the outdated result during the rebuild.
                $this->touch($key, time() - $this->lifetime + min(self::REBUILD_DELAY, $this->lifetime));
                $this->dispatcher->dispatch(RebuildCache::class, ['key' => $key]);
            }
            return $row['data'];
        }

        $start = microtime(true);
        $data = $compute();
        if (microtime(true) - $start >= self::MIN_DURATION) {
            $this->write($key, ['method' => $method, 'visibility' => $visibility] + $args, $data);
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
     * @return array|null The keys "created" (timestamp), "args" and "data".
     */
    public function read(string $key): ?array
    {
        $row = $this->connection
            ->executeQuery('SELECT `created`, `args`, `data` FROM `reference_cache` WHERE `id` = ?', [$key])
            ->fetchAssociative();
        if (!$row) {
            return null;
        }
        $args = json_decode((string) $row['args'], true);
        $data = json_decode((string) $row['data'], true);
        if (!is_array($args) || !is_array($data)) {
            return null;
        }
        // The date is written by php, so it is compared with php.
        return [
            'created' => (int) strtotime((string) $row['created']),
            'args' => $args,
            'data' => $data,
        ];
    }

    public function write(string $key, array $args, array $data): void
    {
        $args = json_encode($args);
        $data = json_encode($data);
        if ($args === false || $data === false) {
            return;
        }
        $this->connection->executeStatement(
            'DELETE FROM `reference_cache` WHERE `id` = ? OR `created` < ?',
            [$key, date('Y-m-d H:i:s', time() - self::PURGE_AGE)]
        );
        $this->connection->insert('reference_cache', [
            'id' => $key,
            'created' => date('Y-m-d H:i:s'),
            'args' => $args,
            'data' => $data,
        ]);
    }

    public function touch(string $key, int $created): void
    {
        $this->connection->update('reference_cache', ['created' => date('Y-m-d H:i:s', $created)], ['id' => $key]);
    }

    public function clear(): void
    {
        $this->connection->executeStatement('DELETE FROM `reference_cache`');
    }
}
