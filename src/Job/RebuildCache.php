<?php declare(strict_types=1);

namespace Reference\Job;

use Omeka\Job\AbstractJob;
use Reference\Stdlib\ResultsCache;

/**
 * Rebuild outdated results of the cache of references.
 *
 * The keys are a list, so the module JobQueue merges the rebuilds dispatched
 * while the job is waiting.
 */
class RebuildCache extends AbstractJob
{
    public function perform(): void
    {
        $services = $this->getServiceLocator();

        /** @var \Reference\Stdlib\ResultsCache $resultsCache */
        $resultsCache = $services->get('Reference\ResultsCache');

        // The arg "key" is the one of the jobs queued by a previous version.
        $keys = array_filter(array_map('strval', (array) ($this->getArg('keys') ?? $this->getArg('key'))));
        foreach (array_unique($keys) as $key) {
            if ($this->shouldStop()) {
                return;
            }
            $this->rebuild($resultsCache, $key);
        }
    }

    protected function rebuild(ResultsCache $resultsCache, string $key): void
    {
        $row = $resultsCache->read($key);
        if (!$row) {
            return;
        }

        $args = $row['args'];
        $method = $args['method'] ?? null;
        if (!in_array($method, ['list', 'initials', 'count', 'countResources'], true)) {
            return;
        }

        // A new service, without option "cache", computes the result.
        /** @var \Reference\Stdlib\References $references */
        $references = $this->getServiceLocator()->build('Reference\References');
        $data = $references
            ->setVisibility($args['visibility'])
            ->__invoke($args['metadata'] ?? [], $args['query'] ?? [], $args['options'] ?? [])
            ->$method();

        $resultsCache->write($key, $args, $data);
    }
}
