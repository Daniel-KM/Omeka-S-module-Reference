<?php declare(strict_types=1);

namespace Reference\Job;

use Omeka\Job\AbstractJob;

/**
 * Rebuild an outdated result of the cache of references.
 */
class RebuildCache extends AbstractJob
{
    public function perform(): void
    {
        $services = $this->getServiceLocator();

        /** @var \Reference\Stdlib\ResultsCache $resultsCache */
        $resultsCache = $services->get('Reference\ResultsCache');
        $key = (string) $this->getArg('key');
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
        $references = $services->build('Reference\References');
        $data = $references
            ->setVisibility($args['visibility'])
            ->__invoke($args['metadata'] ?? [], $args['query'] ?? [], $args['options'] ?? [])
            ->$method();

        $resultsCache->write($key, $args, $data);
    }
}
