<?php declare(strict_types=1);

namespace ReferenceTest\Stdlib;

use CommonTest\AbstractHttpControllerTestCase;
use Omeka\Job\Dispatcher;
use Omeka\Job\DispatchStrategy\StrategyInterface;
use Reference\Job\RebuildCache;
use Reference\Job\WarmCache;
use Reference\Stdlib\PendingResultsException;
use Reference\Stdlib\ResultsCache;
use ReferenceTest\ReferenceTestTrait;

/**
 * Tests the cache of the references that are slow to compute.
 */
class ResultsCacheTest extends AbstractHttpControllerTestCase
{
    use ReferenceTestTrait;

    /**
     * @var \Reference\Stdlib\ResultsCache
     */
    protected $resultsCache;

    /**
     * A dispatcher that records the jobs without running them.
     */
    protected $dispatcher;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
        $entityManager = $this->getEntityManager();
        $this->dispatcher = new class($entityManager) extends Dispatcher {
            public $dispatched = [];

            public $jobs = [];

            protected $em;

            public function __construct($entityManager)
            {
                $this->em = $entityManager;
            }

            /**
             * Store a waiting job, like a queue, without running it.
             */
            public function dispatch($class, $args = null, ?StrategyInterface $strategy = null)
            {
                $this->dispatched[] = [$class, $args];
                $job = new \Omeka\Entity\Job();
                $job->setClass($class);
                $job->setArgs($args);
                $job->setStatus(\Omeka\Entity\Job::STATUS_STARTING);
                $job->setStarted(new \DateTime('now'));
                $this->em->persist($job);
                $this->em->flush();
                $this->jobs[] = $job->getId();
                return $job;
            }
        };
        $this->resultsCache = new ResultsCache($this->connection(), $this->dispatcher);
        $this->resultsCache->clear();
    }

    public function tearDown(): void
    {
        if ($this->dispatcher->jobs) {
            $this->connection()->executeStatement('DELETE FROM `job` WHERE `id` IN (?)', [$this->dispatcher->jobs], [\Doctrine\DBAL\Connection::PARAM_INT_ARRAY]);
        }
        $this->resultsCache->clear();
        $this->cleanupResources();
        parent::tearDown();
    }

    protected function connection(): \Doctrine\DBAL\Connection
    {
        return $this->getServiceLocator()->get('Omeka\Connection');
    }

    protected function countRows(): int
    {
        return (int) $this->connection()->executeQuery('SELECT COUNT(*) FROM `reference_cache`')->fetchOne();
    }

    public function testQuickResultIsNotKept(): void
    {
        $data = $this->resultsCache->get('list', ['quick'], ResultsCache::PUBLIC, fn () => ['a' => 1]);
        $this->assertSame(['a' => 1], $data);
        $this->assertSame(0, $this->countRows());
    }

    public function testSlowResultIsKeptAndRead(): void
    {
        $slow = function (): array {
            usleep((int) (ResultsCache::MIN_DURATION * 1000000) + 50000);
            return ['a' => 1, 'b' => [2, 3]];
        };
        $this->assertSame(['a' => 1, 'b' => [2, 3]], $this->resultsCache->get('list', ['slow'], ResultsCache::PUBLIC, $slow));
        $this->assertSame(1, $this->countRows());

        $fail = function (): array {
            throw new \RuntimeException('The result should be read from the cache.');
        };
        $this->assertSame(['a' => 1, 'b' => [2, 3]], $this->resultsCache->get('list', ['slow'], ResultsCache::PUBLIC, $fail));
        $this->assertSame([], $this->dispatcher->dispatched);

        // The visibility is a part of the key.
        $this->assertNotSame(
            $this->resultsCache->key('list', ['slow'], ResultsCache::PUBLIC),
            $this->resultsCache->key('list', ['slow'], ResultsCache::VIEW_ALL)
        );
    }

    public function testOutdatedResultIsReturnedAndRebuiltOnce(): void
    {
        $key = $this->resultsCache->key('list', ['old'], ResultsCache::PUBLIC);
        $this->resultsCache->write($key, ['method' => 'list'], ['old' => 1]);
        $this->resultsCache->touch($key, time() - ResultsCache::LIFETIME - 10);

        $fail = function (): array {
            throw new \RuntimeException('The outdated result should be returned.');
        };
        $this->assertSame(['old' => 1], $this->resultsCache->get('list', ['old'], ResultsCache::PUBLIC, $fail));
        $this->assertSame([[RebuildCache::class, ['keys' => [$key]]]], $this->dispatcher->dispatched);

        // During the rebuild, the outdated result is used without a new job,
        // even when the job waits in a queue for a long time.
        $this->setJob(end($this->dispatcher->jobs), 'starting', '-30 minutes');
        $this->assertSame(['old' => 1], $this->resultsCache->get('list', ['old'], ResultsCache::PUBLIC, $fail));
        $this->assertCount(1, $this->dispatcher->dispatched);

        // A job ended without result is dispatched again.
        $this->setJob(end($this->dispatcher->jobs), 'error');
        $this->assertSame(['old' => 1], $this->resultsCache->get('list', ['old'], ResultsCache::PUBLIC, $fail));
        $this->assertCount(2, $this->dispatcher->dispatched);

        // A job running for too long is considered dead.
        $this->setJob(end($this->dispatcher->jobs), 'in_progress', '-' . (ResultsCache::JOB_TIMEOUT + 60) . ' seconds');
        $this->assertSame(['old' => 1], $this->resultsCache->get('list', ['old'], ResultsCache::PUBLIC, $fail));
        $this->assertCount(3, $this->dispatcher->dispatched);
    }

    public function testSavedResourceOutdatesTheResults(): void
    {
        $key = $this->resultsCache->key('list', ['saved'], ResultsCache::PUBLIC);
        $this->resultsCache->write($key, ['method' => 'list'], ['old' => 1]);

        // The real cache is outdated by the listener of the module.
        $services = $this->getServiceLocator();
        $services->setAllowOverride(true);
        $services->setService('Reference\ResultsCache', $this->resultsCache);
        $services->setAllowOverride(false);
        $this->api()->create('items', []);

        $fail = function (): array {
            throw new \RuntimeException('The outdated result should be returned.');
        };
        $this->assertSame(['old' => 1], $this->resultsCache->get('list', ['saved'], ResultsCache::PUBLIC, $fail));
        $this->assertSame([[RebuildCache::class, ['keys' => [$key]]]], $this->dispatcher->dispatched);

        // The outdated result is not purged by the next write.
        $this->resultsCache->write($this->resultsCache->key('list', ['other'], ResultsCache::PUBLIC), ['method' => 'list'], ['b' => 2]);
        $this->assertNotNull($this->resultsCache->read($key));
    }

    protected function setJob(int $jobId, string $status, string $started = 'now'): void
    {
        $this->connection()->update('job', [
            'status' => $status,
            'started' => (new \DateTime($started))->format('Y-m-d H:i:s'),
        ], ['id' => $jobId]);
    }

    /**
     * The references use the cache only with the option "cache".
     */
    public function testReferencesUseTheCacheWithOption(): void
    {
        $this->createItem(['dcterms:subject' => [['@value' => 'ZzCache Gamma']]]);
        $metadata = ['fields' => ['dcterms:subject']];
        $options = ['filters' => ['begin' => ['ZzCache']]];
        $args = ['metadata' => $metadata, 'query' => [], 'options' => $options];
        $key = $this->resultsCache->key('list', $args, ResultsCache::VIEW_ALL);
        $this->resultsCache->write($key, ['method' => 'list', 'visibility' => ResultsCache::VIEW_ALL] + $args, ['cached' => true]);

        $references = $this->getServiceLocator()->get('Reference\References');
        $this->assertSame(['cached' => true], $references($metadata, [], ['cache' => true] + $options)->list());
        $result = $references($metadata, [], $options)->list();
        $this->assertSame(['ZzCache Gamma'], array_column($result['fields']['o:references'], 'val'));
    }

    /**
     * The job computes the same result than the references without cache.
     */
    public function testJobRebuildsTheResult(): void
    {
        $this->createItem(['dcterms:subject' => [['@value' => 'ZzCache Alpha'], ['@value' => 'ZzCache Beta']]]);
        $this->createItem(['dcterms:subject' => [['@value' => 'ZzCache Alpha']]]);

        $metadata = ['fields' => ['dcterms:subject']];
        $options = ['filters' => ['begin' => ['ZzCache']], 'first' => true];
        $expected = $this->getServiceLocator()->get('Reference\References')($metadata, [], $options)->list();

        $key = md5('zz-reference-job');
        $args = [
            'method' => 'list',
            'visibility' => ResultsCache::VIEW_ALL,
            'metadata' => $metadata,
            'query' => [],
            'options' => $options,
        ];
        $this->resultsCache->write($key, $args, ['outdated' => true]);
        // A second result, merged in the same job by the module JobQueue.
        $key2 = md5('zz-reference-job-2');
        $this->resultsCache->write($key2, $args, ['outdated' => true]);

        // The job is stored, since it checks its status to stop.
        $job = new \Omeka\Entity\Job();
        $job->setClass(RebuildCache::class);
        $job->setArgs(['keys' => [$key, $key2]]);
        $job->setStatus(\Omeka\Entity\Job::STATUS_IN_PROGRESS);
        $job->setStarted(new \DateTime('now'));
        $this->getEntityManager()->persist($job);
        $this->getEntityManager()->flush();
        $this->dispatcher->jobs[] = $job->getId();
        (new RebuildCache($job, $this->getServiceLocator()))->perform();

        foreach ([$key, $key2] as $rebuiltKey) {
            $row = $this->resultsCache->read($rebuiltKey);
            $this->assertSame($expected, $row['data']);
            $this->assertSame($args, $row['args']);
        }
    }

    /**
     * A missing list of fields whose other lists are slow is prepared in a job.
     */
    public function testMissingResultOfSlowGroupIsPending(): void
    {
        $args = ['metadata' => ['fields' => ['dcterms:subject']], 'query' => []];
        $slow = ['options' => ['filters' => ['begin' => ['A']]]] + $args;
        $key = $this->resultsCache->key('list', $slow, ResultsCache::PUBLIC);
        $this->resultsCache->write($key, ['method' => 'list', 'visibility' => ResultsCache::PUBLIC] + $slow, ['a' => 1]);

        $missing = ['options' => ['filters' => ['begin' => ['B']]]] + $args;
        $fail = function (): array {
            throw new \RuntimeException('The missing result should be prepared in a job.');
        };
        foreach ([1, 2] as $request) {
            try {
                $this->resultsCache->get('list', $missing, ResultsCache::PUBLIC, $fail, true);
                $this->fail('The result should be pending.');
            } catch (PendingResultsException $e) {
            }
        }
        $missingKey = $this->resultsCache->key('list', $missing, ResultsCache::PUBLIC);
        $this->assertSame([[RebuildCache::class, ['keys' => [$missingKey]]]], $this->dispatcher->dispatched);
        $this->assertNull($this->resultsCache->read($missingKey)['data']);

        // A job ended without result is dispatched again.
        $this->setJob(end($this->dispatcher->jobs), 'completed');
        try {
            $this->resultsCache->get('list', $missing, ResultsCache::PUBLIC, $fail, true);
            $this->fail('The result should be pending.');
        } catch (PendingResultsException $e) {
        }
        $this->assertCount(2, $this->dispatcher->dispatched);

        // A job that did not start after a while, for example when the queue of
        // the module JobQueue is not processed, does not block the display.
        $this->setJob(end($this->dispatcher->jobs), 'starting', '-' . (ResultsCache::WAIT_DELAY + 60) . ' seconds');
        $this->assertSame(['b' => 2], $this->resultsCache->get('list', $missing, ResultsCache::PUBLIC, fn () => ['b' => 2], true));
        $this->assertSame(['b' => 2], $this->resultsCache->read($missingKey)['data']);
        $this->assertCount(2, $this->dispatcher->dispatched);

        // Without deferral, as for a count, the result is computed.
        $this->assertSame(['b' => 2], $this->resultsCache->get('list', $missing, ResultsCache::PUBLIC, fn () => ['b' => 2]));
    }

    /**
     * On a small base, nothing is slow, so a missing list is computed.
     */
    public function testMissingResultOfUnknownGroupIsComputed(): void
    {
        $args = ['metadata' => ['fields' => ['dcterms:creator']], 'query' => [], 'options' => []];
        $this->assertSame(['c' => 3], $this->resultsCache->get('list', $args, ResultsCache::PUBLIC, fn () => ['c' => 3], true));
        $this->assertSame([], $this->dispatcher->dispatched);
    }

    /**
     * The job prepares the same results than the display of the block.
     */
    public function testWarmCacheUsesTheKeysOfTheDisplay(): void
    {
        $services = $this->getServiceLocator();
        $services->setAllowOverride(true);
        $services->setService(\Omeka\Job\Dispatcher::class, $this->dispatcher);
        // Every result is kept, because the test base is small.
        $services->setService('Reference\ResultsCache', new ResultsCache($this->connection(), $this->dispatcher, ResultsCache::LIFETIME, 0.0));

        $this->createItem(['dcterms:subject' => [['@value' => 'ZzWarm Alpha'], ['@value' => 'Beta ZzWarm']]]);
        $site = $this->getTestSite();
        $data = [
            'fields' => ['dcterms:subject'],
            'by_initial' => true,
            'skiplinks' => true,
            'headings' => true,
            'link_to_single' => true,
            'total' => true,
        ];
        $page = $this->api()->create('site_pages', [
            'o:site' => ['o:id' => $site->id()],
            'o:title' => 'Zz warm',
            'o:slug' => 'zz-reference-warm',
            'o:block' => [['o:layout' => 'reference', 'o:data' => $data]],
        ])->getContent();
        // The page is removed before the site, that may be created for the test.
        array_unshift($this->createdResources, ['type' => 'site_pages', 'id' => $page->id()]);
        $this->assertSame([[WarmCache::class, ['page_ids' => [$page->id()]]]], $this->dispatcher->dispatched);

        // The job checks its status, so it is stored.
        $entityManager = $this->getEntityManager();
        $job = new \Omeka\Entity\Job();
        $job->setClass(WarmCache::class);
        $job->setStatus(\Omeka\Entity\Job::STATUS_IN_PROGRESS);
        $job->setArgs(['page_ids' => [$page->id()]]);
        $entityManager->persist($job);
        $entityManager->flush();
        (new WarmCache($job, $services))->perform();
        $entityManager->remove($job);
        $entityManager->flush();
        $rows = $this->countRows();
        $this->assertGreaterThan(0, $rows);

        // The display reads the prepared results without new ones.
        $blockLayout = $services->get('Omeka\BlockLayoutManager')->get('reference');
        $blockData = $page->blocks()[0]->data();
        foreach ([null, 'Z', 'B'] as $begin) {
            [$fields, $query, $options] = $blockLayout->referencesArgs($blockData, $begin);
            $services->build('Reference\References')->listForDisplay($fields, $query, $options);
        }
        $this->assertSame($rows, $this->countRows());
    }

    public function testWarmCacheUsesTheKeysOfTheTree(): void
    {
        $services = $this->getServiceLocator();
        $services->setAllowOverride(true);
        $services->setService(\Omeka\Job\Dispatcher::class, $this->dispatcher);
        // Every result is kept, because the test base is small.
        $services->setService('Reference\ResultsCache', new ResultsCache($this->connection(), $this->dispatcher, ResultsCache::LIFETIME, 0.0));

        $this->createItem(['dcterms:subject' => [['@value' => 'ZzTree Europe'], ['@value' => 'ZzTree France']]]);
        $site = $this->getTestSite();
        $data = [
            'fields' => ['dcterms:subject'],
            'tree' => "ZzTree Europe\n- ZzTree France\n- ZzTree Italy",
            'query' => '',
            'link_to_single' => true,
            'expanded' => true,
        ];
        $page = $this->api()->create('site_pages', [
            'o:site' => ['o:id' => $site->id()],
            'o:title' => 'Zz tree',
            'o:slug' => 'zz-reference-tree',
            'o:block' => [['o:layout' => 'referenceTree', 'o:data' => $data]],
        ])->getContent();
        array_unshift($this->createdResources, ['type' => 'site_pages', 'id' => $page->id()]);
        $this->assertSame([[WarmCache::class, ['page_ids' => [$page->id()]]]], $this->dispatcher->dispatched);

        $entityManager = $this->getEntityManager();
        $job = new \Omeka\Entity\Job();
        $job->setClass(WarmCache::class);
        $job->setStatus(\Omeka\Entity\Job::STATUS_IN_PROGRESS);
        $job->setArgs(['page_ids' => [$page->id()]]);
        $entityManager->persist($job);
        $entityManager->flush();
        (new WarmCache($job, $services))->perform();
        $entityManager->remove($job);
        $entityManager->flush();
        $rows = $this->countRows();
        $this->assertGreaterThan(0, $rows);

        // The display reads the prepared tree, without pending message.
        $options = $page->blocks()[0]->data();
        $tree = $options['tree'];
        $query = $options['query'];
        unset($options['tree']);
        $options['cache'] = 'defer';
        // The display adds its own options before getting the tree.
        // @see \Reference\View\Helper\References::displayTree()
        $options += [
            'type' => 'properties',
            'resource_name' => 'items',
            'branch' => null,
            'raw' => false,
            'search_config' => '',
            'thumbnail' => '',
            'custom_url' => false,
            'first' => true,
            'initial' => false,
        ];
        $result = $services->get('ControllerPluginManager')->get('referenceTree')->getTree($tree, $query, $options);
        $this->assertSame(['ZzTree Europe', 'ZzTree France', 'ZzTree Italy'], array_column($result, 'val'));
        $this->assertSame([1, 1, 0], array_column($result, 'total'));
        $this->assertSame($rows, $this->countRows());
    }

    public function testMissingTreeOfSlowGroupIsPending(): void
    {
        $services = $this->getServiceLocator();
        $services->setAllowOverride(true);
        $services->setService(\Omeka\Job\Dispatcher::class, $this->dispatcher);
        $services->setService('Reference\ResultsCache', $this->resultsCache);

        // A previous result of the same fields and query was slow.
        $slow = ['metadata' => ['tree' => ['dcterms:subject']], 'query' => [], 'options' => ['other' => true]];
        $key = $this->resultsCache->key('list', $slow, ResultsCache::VIEW_ALL);
        $this->resultsCache->write($key, ['method' => 'list', 'visibility' => ResultsCache::VIEW_ALL] + $slow, ['a' => 1]);

        $levels = [['ZzSlow' => 0]];
        $options = ['fields' => ['dcterms:subject'], 'cache' => 'defer'];
        $html = $services->get('ViewRenderer')->plugin('references')->displayTree($levels, [], $options);
        $this->assertStringContainsString('references-pending', $html);
    }
}
