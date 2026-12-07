<?php declare(strict_types=1);

namespace Reference\Job;

use Doctrine\DBAL\Connection;
use Omeka\Job\AbstractJob;
use Reference\Stdlib\ResultsCache;

/**
 * Prepare the cache of the reference blocks, so visitors do not wait for them.
 *
 * Only the results that are slow to compute are kept, so the job does nothing
 * on a small base, except to compute the references once.
 */
class WarmCache extends AbstractJob
{
    public function perform(): void
    {
        $services = $this->getServiceLocator();
        if (!(int) $services->get('Omeka\Settings')->get('reference_cache_lifetime', ResultsCache::LIFETIME / 3600)) {
            return;
        }

        /** @var \Reference\Stdlib\ResultsCache $resultsCache */
        $resultsCache = $services->get('Reference\ResultsCache');
        $resultsCache->setRefresh(true);

        /** @var \Reference\Site\BlockLayout\Reference $blockLayout */
        $blockLayout = $services->get('Omeka\BlockLayoutManager')->get('reference');

        $sql = 'SELECT `id`, `layout`, `data`, `layout_data` FROM `site_page_block` WHERE `layout` IN (:layouts)';
        $params = ['layouts' => ['reference', 'referenceTree']];
        $types = ['layouts' => Connection::PARAM_STR_ARRAY];
        $pageIds = array_values(array_filter(array_map('intval', (array) $this->getArg('page_ids', []))));
        if ($pageIds) {
            $sql .= ' AND `page_id` IN (:page_ids)';
            $params['page_ids'] = $pageIds;
            $types['page_ids'] = Connection::PARAM_INT_ARRAY;
        }
        $blocks = $services->get('Omeka\Connection')->executeQuery($sql, $params, $types)->fetchAllAssociative();

        // The results for the users who can view all are prepared only when the
        // user who runs the job can view all, because the queries use the api.
        $visibilities = [ResultsCache::PUBLIC];
        if ($services->get('Omeka\Acl')->userIsAllowed(\Omeka\Entity\Resource::class, 'view-all')) {
            $visibilities[] = ResultsCache::VIEW_ALL;
        }

        $logger = $services->get('Omeka\Logger');
        foreach ($blocks as $block) {
            if ($this->shouldStop()) {
                return;
            }
            $data = json_decode((string) $block['data'], true) ?: [];
            $layoutData = json_decode((string) $block['layout_data'], true) ?: [];
            $start = microtime(true);
            foreach ($visibilities as $visibility) {
                $block['layout'] === 'referenceTree'
                    ? $this->warmTree($data, $visibility)
                    : $this->warmBlock($blockLayout, $data, $layoutData['template_name'] ?? '', $visibility);
            }
            $logger->info(
                'Reference block #{block_id}: cache prepared in {duration} seconds.', // @translate
                ['block_id' => $block['id'], 'duration' => round(microtime(true) - $start, 1)]
            );
        }
    }

    /**
     * Compute the tree of a block like its template.
     *
     * @see \Reference\Site\BlockLayout\ReferenceTree::render()
     * @see \Reference\View\Helper\References::displayTree()
     */
    protected function warmTree(array $data, string $visibility): void
    {
        $references = $this->getServiceLocator()->build('Reference\References')->setVisibility($visibility);
        $tree = $data['tree'] ?? [];
        $query = $data['query'] ?? [];
        unset($data['tree']);
        $data['cache'] = true;
        (new \Reference\Stdlib\ReferenceTree($references))->getTree($tree, $query, $data);
    }

    /**
     * Compute the references of a block like its templates.
     *
     * @see view/common/block-layout/reference.phtml
     * @see view/common/block-template/reference-grid.phtml
     * @see view/common/block-template/reference-index.phtml
     */
    protected function warmBlock($blockLayout, array $data, string $template, string $visibility): void
    {
        $services = $this->getServiceLocator();
        $references = fn () => $services->build('Reference\References')->setVisibility($visibility);

        [$fields, $query, $options] = $blockLayout->referencesArgs($data);
        if ($template === 'reference-index') {
            $references()->__invoke($fields, $query, $options)->count();
            return;
        }

        $result = $references()->listForDisplay($fields, $query, $options);
        if (empty($data['by_initial'])) {
            return;
        }

        // Each initial is a page of the block, linked like the skip links.
        // @see view/common/reference-skiplinks.phtml
        $initials = [];
        foreach ($result['initials'] as $initialsField) {
            foreach (array_keys($initialsField['o:references'] ?? []) as $initial) {
                $initial = (string) $initial;
                $initials[] = preg_match('/\W|\d/u', $initial) ? '0-9' : mb_strtoupper($initial);
            }
        }
        foreach (array_unique($initials) as $initial) {
            [$fields, $query, $options] = $blockLayout->referencesArgs($data, $initial);
            $references()->listForDisplay($fields, $query, $options);
        }
    }
}
