<?php declare(strict_types=1);

namespace Reference\Service\Stdlib;

use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;
use Reference\Stdlib\ResultsCache;

class ResultsCacheFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $name, ?array $options = null)
    {
        $lifetime = $services->get('Omeka\Settings')->get('reference_cache_lifetime', ResultsCache::LIFETIME / 3600);
        return new ResultsCache(
            $services->get('Omeka\Connection'),
            $services->get(\Omeka\Job\Dispatcher::class),
            (int) $lifetime * 3600
        );
    }
}
