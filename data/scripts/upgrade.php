<?php declare(strict_types=1);

namespace Reference;

use Common\Stdlib\PsrMessage;

/**
 * @var Module $this
 * @var \Laminas\ServiceManager\ServiceLocatorInterface $services
 * @var string $newVersion
 * @var string $oldVersion
 *
 * @var \Omeka\Api\Manager $api
 * @var \Omeka\View\Helper\Url $url
 * @var \Laminas\Log\Logger $logger
 * @var \Omeka\Settings\Settings $settings
 * @var \Doctrine\DBAL\Connection $connection
 * @var \Doctrine\ORM\EntityManager $entityManager
 * @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger
 */
$plugins = $services->get('ControllerPluginManager');
$helpers = $services->get('ViewHelperManager');
$url = $helpers->get('url');
$api = $plugins->get('api');
$logger = $services->get('Omeka\Logger');
$settings = $services->get('Omeka\Settings');
$translate = $plugins->get('translate');
$translator = $services->get('MvcTranslator');
$connection = $services->get('Omeka\Connection');
$messenger = $plugins->get('messenger');
$entityManager = $services->get('Omeka\EntityManager');

$defaultConfig = require dirname(__DIR__, 2) . '/config/module.config.php';

if (!method_exists($this, 'checkModuleActiveVersion') || !$this->checkModuleActiveVersion('Common', '3.4.98')) {
    $message = new \Omeka\Stdlib\Message(
        $translate('The module %1$s should be upgraded to version %2$s or later.'), // @translate
        'Common', '3.4.98'
    );
    $messenger->addError($message);
    throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $translate('Missing requirement. Unable to upgrade.')); // @translate
}

if (version_compare($oldVersion, '3.4.7', '<')) {
    // Tree conversion functions inlined from Stdlib\ReferenceTree, since
    // plugin constructors have been refactored since these versions.
    $convertTreeToLevels = function (string $dashTree): array {
        $values = array_filter(array_map('trim', explode("\n", strtr($dashTree, ["\r\n" => "\n", "\n\r" => "\n", "\r" => "\n"]))));
        return array_reduce($values, function ($result, $item) {
            $first = substr($item, 0, 1);
            $space = strpos($item, ' ');
            $level = ($first !== '-' || $space === false) ? 0 : $space;
            $value = trim($level == 0 ? $item : substr($item, $space));
            $result[] = [$value => $level];
            return $result;
        }, []);
    };
    $convertFlatLevelsToTree = function (array $levels): string {
        $tree = array_map(fn ($v, $k) => $v ? str_repeat('-', $v) . ' ' . trim($k) : trim($k), $levels, array_keys($levels));
        return implode("\n", $tree);
    };
}

if (version_compare($oldVersion, '3.4.5', '<')) {
    $referenceSlugs = $settings->get('reference_slugs');
    foreach ($referenceSlugs as &$slugData) {
        $slugData['term'] = $slugData['id'];
        unset($slugData['id']);
    }
    unset($slugData);
    $settings->set('reference_slugs', $referenceSlugs);

    $tree = $settings->get('reference_tree_hierarchy', '');
    $settings->set(
        'reference_tree_hierarchy',
        $convertTreeToLevels($tree)
    );

    $settings->set(
        'reference_resource_name',
        $defaultConfig['reference']['config']['reference_resource_name'] ?? null
    );
    $settings->set(
        'reference_total',
        $defaultConfig['reference']['config']['reference_total'] ?? null
    );
}

if (version_compare($oldVersion, '3.4.7', '<')) {
    $tree = $settings->get('reference_tree_hierarchy') ?: [];
    $tree = (array) $tree;
    $treeString = $convertFlatLevelsToTree($tree);
    $settings->set(
        'reference_tree_hierarchy',
        $convertTreeToLevels($treeString)
    );

    $repository = $entityManager->getRepository(\Omeka\Entity\SitePageBlock::class);
    $blocks = $repository->findBy(['layout' => 'reference']);
    foreach ($blocks as $block) {
        $data = $block->getData();
        if (empty($data['reference']['tree']) || $data['reference']['mode'] !== 'tree') {
            continue;
        }
        $treeString = $convertFlatLevelsToTree($data['reference']['tree']);
        $data['reference']['tree'] = $convertTreeToLevels($treeString);
        $block->setData($data);
        $entityManager->persist($block);
    }
    $entityManager->flush();
}

if (version_compare($oldVersion, '3.4.9', '<')) {
    // Append item pool (query) to reference block.
    $sql = <<<'SQL'
        UPDATE site_page_block
        SET data = CONCAT('{"reference":{"order":{"alphabetic":"ASC"},"query":[],', SUBSTR(data, 15))
        WHERE layout = "reference";
        SQL;
    $connection->executeStatement($sql);
}

if (version_compare($oldVersion, '3.4.10', '<')) {
    $settings->set('reference_tree_query_type', $settings->get('reference_query_type'));
    $settings->delete('reference_query_type');

    $repository = $entityManager->getRepository(\Omeka\Entity\SitePageBlock::class);
    /** @var \Omeka\Entity\SitePageBlock[] $blocks */
    $blocks = $repository->findBy(['layout' => 'reference']);
    foreach ($blocks as $block) {
        $data = $block->getData();
        $mode = empty($data['reference']['mode']) ? null : $data['reference']['mode'];
        $data['args'] = $data['reference'];
        unset($data['reference']);
        unset($data['args']['mode']);
        switch ($mode) {
            case 'list':
                unset($data['args']['tree']);
                unset($data['options']['query_type']);
                unset($data['options']['branch']);
                unset($data['options']['expanded']);
                break;
            case 'tree':
                $block->setLayout('referenceTree');
                unset($data['args']['type']);
                unset($data['args']['order']);
                unset($data['options']['skiplinks']);
                unset($data['options']['headings']);
                break;
            default:
                $data = $defaultConfig['reference']['block_settings']['args'] ?? null;
                break;
        }
        $block->setData($data);
        $entityManager->persist($block);
    }
    $entityManager->flush();
}

if (version_compare($oldVersion, '3.4.16', '<')) {
    $properties = [];
    foreach ($api->search('properties')->getContent() as $property) {
        $properties[$property->id()] = $property->term();
    }

    $resourceClasses = [];
    foreach ($api->search('resource_classes')->getContent() as $resourceClass) {
        $resourceClasses[$resourceClass->id()] = $resourceClass->term();
    }

    $referenceSlugs = $settings->get('reference_slugs') ?: [];
    foreach ($referenceSlugs as $slug => &$slugData) {
        $slugData['term'] = $slugData['type'] === 'resource_classes'
            ? @$resourceClasses[$slugData['term']]
            : @$properties[$slugData['term']];
        if (empty($slugData['term'])) {
            unset($referenceSlugs[$slug]);
        }
    }
    unset($slugData);
    $settings->set('reference_slugs', $referenceSlugs);
}

if (version_compare($oldVersion, '3.4.23.3', '<')) {
    $message = new PsrMessage(
        'This release changed some features, so check your theme: the config has been moved to each site; the key "o-module-reference:values" is replaced by "o:references"; the helper $this->reference() is deprecated and is now an alias of $this->references().' // @translate
    );
    $messenger->addWarning($message);
    $message = new PsrMessage(
        'If you want to keep old features, use release 3.4.22.3.' // @translate
    );
    $messenger->addWarning($message);

    // Convert the main tree if any into a standard page with block Reference Tree.
    if ($settings->get('reference_tree_enabled')) {
        $term = $settings->get('reference_tree_term');
        $hierarchy = $settings->get('reference_tree_hierarchy');
        if ($term && $hierarchy) {
            $branch = $settings->get('reference_tree_branch');
            $queryType = $settings->get('reference_tree_query_type');
            $expanded = $settings->get('reference_tree_expanded');
            $sites = $entityManager->getRepository(\Omeka\Entity\Site::class)->findAll();
            foreach ($sites as $site) {
                // Check if the site page slug exists.
                $sitePageSlug = $api->searchOne('site_pages', ['site_id' => $site->getId(), 'slug' => 'reference-tree'])->getContent();
                $sitePageSlug = $sitePageSlug ? 'reference-tree-' . random_int(10000, 99999) : 'reference-tree';

                $page = new \Omeka\Entity\SitePage();
                $page->setSite($site);
                $page->setTitle('Tree of references');
                $page->setSlug($sitePageSlug);
                $page->setIsPublic(true);
                $page->setCreated(new \DateTime('now'));

                $block = new \Omeka\Entity\SitePageBlock();
                $block->setLayout('referenceTree');
                $block->setPage($page);
                $block->setPosition(1);
                $block->setData([
                    'heading' => 'Tree of references ({total} total)',
                    'term' => $term,
                    'tree' => $hierarchy,
                    'resource_name' => 'items',
                    'query' => [],
                    'query_type' => $queryType,
                    'link_to_single' => true,
                    'custom_url' => false,
                    'total' => true,
                    'branch' => $branch,
                    'expanded' => $expanded,
                    'template' => '',
                ]);

                $entityManager->persist($page);
                $entityManager->persist($block);
                // Flush below.
            }

            $message = new PsrMessage(
                'The main tree of references (/reference-tree) is now available only as a page block, not as a special page.' // @translate
            );
            $messenger->addWarning($message);
            if (count($sites)) {
                $message = new PsrMessage(
                    'A new page with the tree of references (/page/reference-tree) has been added to {count} sites with the existing config.', // @translate
                    ['count' => count($sites)]
                );
                $messenger->addSuccess($message);
            }
        }
    }

    $removeds = [
        'reference_tree_enabled',
        'reference_tree_term',
        'reference_tree_hierarchy',
        'reference_tree_branch',
        'reference_tree_query_type',
        'reference_tree_expanded',
    ];
    foreach ($removeds as $removed) {
        $settings->delete($removed);
    }

    // Update the args of the site page block for referenceTree.
    $repository = $entityManager->getRepository(\Omeka\Entity\SitePageBlock::class);
    /** @var \Omeka\Entity\SitePageBlock[] $blocks */
    $blocks = $repository->findBy(['layout' => 'referenceTree']);
    foreach ($blocks as $block) {
        $data = $block->getData();
        $data = ($data['args'] ?? []) + ($data['options'] ?? []);
        unset($data['termId']);
        $block->setData($data);
        $entityManager->persist($block);
    }

    /**
     * List properties and resource classes by term.
     *
     * @return array
     */
    $listTerms = function (): array {
        /** @var \Doctrine\DBAL\Connection $connection */
        $connection = $this->getServiceLocator()->get('Omeka\Connection');

        $terms = [];

        $qb = $connection->createQueryBuilder();
        $qb
            ->select(
                'DISTINCT CONCAT(vocabulary.prefix, ":", property.local_name) AS term',
                'property.id AS id'
            )
            ->from('property', 'property')
            ->innerJoin('property', 'vocabulary', 'vocabulary', 'property.vocabulary_id = vocabulary.id');
        $result = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
        $terms['properties'] = array_map('intval', $result);

        $qb = $connection->createQueryBuilder();
        $qb
            ->select(
                'DISTINCT CONCAT(vocabulary.prefix, ":", resource_class.local_name) AS term',
                'resource_class.id AS id'
            )
            ->from('resource_class', 'resource_class')
            ->innerJoin('resource_class', 'vocabulary', 'vocabulary', 'resource_class.vocabulary_id = vocabulary.id');
        $result = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
        $terms['resource_classes'] = array_map('intval', $result);

        return $terms;
    };

    // Update main config.
    $terms = $listTerms();

    $newSlugs = [];
    $slugs = $settings->get('reference_slugs') ?: [];
    // Remove disabled slugs and use terms.
    foreach ($slugs as $slug => $slugData) {
        if (!empty($slugData['active'])
            && isset($terms[$slugData['type']][$slugData['term']])
        ) {
            unset($slugData['active']);
            unset($slugData['type']);
            $newSlugs[$slug] = $slugData;
        }
    }
    $settings->set('reference_slugs', $newSlugs);

    $newOptions = [];
    $removeds = [
        'reference_list_headings' => 'headings',
        'reference_list_skiplinks' => 'skiplinks',
        'reference_total' => 'total',
        'reference_link_to_single' => 'link_to_single',
        'reference_custom_url' => 'custom_url',
    ];
    foreach ($removeds as $removed => $newOption) {
        if ($settings->get($removed)) {
            $newOptions[] = $newOption;
        }
        $settings->delete($removed);
    }
    $settings->set('reference_options', $newOptions);

    // Move advanced site search improvements to module Advanced Search Plus.
    $settings->delete('reference_search_list_values');

    // Move main config to each site.
    $resourceName = $settings->get('reference_resource_name', 'items') ?: 'items';

    $siteIds = $api->search('sites', [], ['initialize' => false, 'returnScalar' => 'id'])->getContent();
    /** @var \Omeka\Settings\SiteSettings $siteSettings */
    $siteSettings = $services->get('Omeka\Settings\Site');
    foreach ($siteIds as $siteId) {
        $siteSettings->setTargetId($siteId);
        $siteSettings->set('reference_resource_name', $resourceName);
        $siteSettings->set('reference_options', $newOptions);
        $siteSettings->set('reference_slugs', $newSlugs);
    }

    $settings->delete('reference_resource_name');
    $settings->delete('reference_options');
    $settings->delete('reference_slugs');

    // Final flush.
    $entityManager->flush();
}

if (version_compare($oldVersion, '3.4.24.3', '<')) {
    $message = new PsrMessage(
        'It is possible now to limit the list of references, for example only the of subjects starting with "a" with argument "filters[begin]=a".' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'It is possible now to list not only references, but resources by reference, for example all documents of an author or all items with each subject.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.32.3', '<')) {
    $message = new PsrMessage(
        'It is possible now to aggregate properties (api and helper).' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.33.3', '<')) {
    $message = new PsrMessage(
        'It is possible now to filter references by data types.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.34.3', '<')) {
    // The table reference_metadata was created here but was dropped in
    // version 3.4.55, so the creation is skipped.
}

if (version_compare($oldVersion, '3.4.35.3', '<')) {
    $repository = $entityManager->getRepository(\Omeka\Entity\SitePageBlock::class);
    /** @var \Omeka\Entity\SitePageBlock[] $blocks */
    $blocks = $repository->findBy(['layout' => 'reference']);
    foreach ($blocks as $block) {
        $data = $block->getData();
        $data['args']['fields'] = [$data['args']['term']];
        // The term is kept for compatibility with old themes, at least until edition of the page.
        $block->setData($data);
        $entityManager->persist($block);
    }
    $entityManager->flush();

    $blocks = $repository->findBy(['layout' => 'referenceIndex']);
    foreach ($blocks as $block) {
        $data = $block->getData();
        $data['args']['fields'] = $data['args']['terms'];
        // The term is kept for compatibility with old themes, at least until edition of the page.
        $block->setData($data);
        $entityManager->persist($block);
    }
    $entityManager->flush();

    $blocks = $repository->findBy(['layout' => 'referenceTree']);
    foreach ($blocks as $block) {
        $data = $block->getData();
        $data['fields'] = [
            $data['term'] ?? (empty($data['fields']) ? 'dcterms:subject' : reset($data['fields'])),
        ];
        // The term is kept for compatibility with old themes, at least until edition of the page.
        $block->setData($data);
        $entityManager->persist($block);
    }
    $entityManager->flush();

    $message = new PsrMessage(
        'It is possible now to aggregate properties in references, for example to get list of people from properties dcterms:creator and dcterms:contributor.' // @translate
    );
    $messenger->addSuccess($message);
    $message = new PsrMessage(
        'Warning: the name of the source properties or classes "term" has been replace by "fields" in pages, so check your theme templates if you updated the default ones of the module.' // @translate
    );
    $messenger->addWarning($message);
    $message = new PsrMessage(
        'It is possible now to get a specific number of initials, for example to get the list of years from standard dates.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.43', '<')) {
    $message = new PsrMessage(
        'Many improvements were done to output references and facets a lot more quickly, in particular for big bases.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.47', '<')) {
    // Index on reference_metadata was added here but the table was dropped
    // in version 3.4.55.
}

if (version_compare($oldVersion, '3.4.48', '<')) {
    // Column change on reference_metadata was done here but the table was
    // dropped in version 3.4.55.
}

if (version_compare($oldVersion, '3.4.49', '<')) {
    // Check for themes with templates to move.
    $globPath = 'themes/*/view/common/block-layout/reference*';
    $globPath = OMEKA_PATH . '/' . $globPath;
    $paths = glob($globPath);
    if ($paths) {
        $start = mb_strlen(OMEKA_PATH . '/');
        $result = [];
        foreach ($paths as $filepath) {
            // Check exception for reference and reference-tree.
            $filename = basename($filepath);
            if (in_array($filename, ['reference.phtml', 'reference-tree.phtml'])) {
                continue;
            }
            $result[] = mb_substr($filepath, $start);
        }

        if ($result) {
            $message = new PsrMessage(
                'Because of the integration of block templates in Omeka S v4.1, you should move custom templates before upgrading the module: move following files from directory "view/common/block-layout/" to "view/common/block-template/" of each theme, except the default files "reference.phtml" and "reference-tree.phtml". Then, you should add all templates from the directory "view/common/block-template/" at the bottom of the file "config/theme.ini" of each theme, for example `block_templates.reference.reference-index = "Reference index custom"`. Matching files: {json}', // @translate
                ['json' => json_encode($result, 448)]
            );
            $logger->warn($message->getMessage(), $message->getContext());
            throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $message->setTranslator($translator));
        }
    }

    /** @see /BlockPlus/data/scripts/upgrade.php */

    $pageRepository = $entityManager->getRepository(\Omeka\Entity\SitePage::class);
    $blocksRepository = $entityManager->getRepository(\Omeka\Entity\SitePageBlock::class);

    /**
     * Replace filled settings "template" by the new layout data for reference.
     *
     * @var \Omeka\Entity\SitePageBlock $block
     */

    $pagesUpdated = [];
    foreach ($blocksRepository->findBy(['layout' => 'referenceIndex']) as $block) {
        $data = $block->getData();
        $block->setLayout('reference');
        $template = $data['options']['template'] ?? null;
        if ($template && $template !== 'common/block-layout/reference') {
            $layoutData = $block->getLayoutData();
            $layoutData['template_name'] = pathinfo($template, PATHINFO_FILENAME);
            $block->setLayoutData($layoutData);
            $pagesUpdated[$block->getPage()->getSite()->getSlug()][$block->getPage()->getSlug()] = $block->getPage()->getSlug();
        }
        unset($data['options']['template']);
        $block->setData($data);
    }

    $entityManager->flush();

    if ($pagesUpdated) {
        $result = array_map('array_values', $pagesUpdated);
        $message = new PsrMessage(
            'The block Reference Index was replaced by a template layout of block Reference. You may check pages: {json}', // @translate
            ['json' => json_encode($result, 448)]
        );
        $messenger->addWarning($message);
        $logger->warn($message->getMessage(), $message->getContext());
    }

    /**
     * Added a warning for default style.
     */
    $pagesUpdated = [];
    foreach ($blocksRepository->findBy(['layout' => 'reference']) as $block) {
        $pagesUpdated[$block->getPage()->getSite()->getSlug()][$block->getPage()->getSlug()] = $block->getPage()->getSlug();
    }
    if ($pagesUpdated) {
        $result = array_map('array_values', $pagesUpdated);
        $message = new PsrMessage(
            'The default heading is now <h2>. Check your theme if you customized it. You may check pages: {json}', // @translate
            ['json' => json_encode($result, 448)]
        );
        $messenger->addWarning($message);
        $logger->warn($message->getMessage(), $message->getContext());
    }
}

if (version_compare($oldVersion, '3.4.50', '<')) {
    /**
     * Migrate blocks of this module to new blocks of Omeka S v4.1.
     *
     * Migrate templates.
     * Replace filled settting "heading" by a specific block "Heading" or "Html".
     * Update settings of block Reference to make it flat.
     *
     * @var \Laminas\Log\Logger $logger
     *
     * @see \Omeka\Db\Migrations\MigrateBlockLayoutData
     */

    // It is not possible to search for templates that use heading, because it
    // is used in many places. So only in doc block.

    // Check themes that use "$heading" in block
    $strings = [
        'themes/*/view/common/block-layout/reference*' => [
            '* @var string $heading',
            'if ($options[\'heading\'])',
        ],
        'themes/*/view/common/block-template/reference*' => [
            '* @var string $heading',
            'if ($options[\'heading\'])',
        ],
        'themes/*/view/common/reference*' => [
            '* @var string $heading',
            'if ($options[\'heading\'])',
        ],
    ];
    $manageModuleAndResources = $this->getManageModuleAndResources();
    $results = [];
    foreach ($strings as $path => $strings) {
        $result = $manageModuleAndResources->checkStringsInFiles($strings, $path);
        if ($result) {
            $results[] = $result;
        }
    }
    if ($results) {
        $message = new PsrMessage(
            'The option "heading" was removed from block Reference and replaced by a block Heading (if module Block Plus is present) or Html. Remove it in the following files before upgrade and automatic conversion: {json}', // @translate
            ['json' => json_encode($results, 448)]
        );
        $logger->err($message->getMessage(), $message->getContext());
        throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $message->setTranslator($translator));
    }

    $pageRepository = $entityManager->getRepository(\Omeka\Entity\SitePage::class);
    $blocksRepository = $entityManager->getRepository(\Omeka\Entity\SitePageBlock::class);

    $viewHelpers = $services->get('ViewHelperManager');
    $escape = $viewHelpers->get('escapeHtml');
    $hasBlockPlus = $this->isModuleActive('BlockPlus');

    $pagesUpdated = [];
    $pagesUpdated2 = [];
    foreach ($pageRepository->findAll() as $page) {
        $pageSlug = $page->getSlug();
        $siteSlug = $page->getSite()->getSlug();
        $position = 0;
        foreach ($page->getBlocks() as $block) {
            $block->setPosition(++$position);
            $layout = $block->getLayout();
            if ($layout !== 'reference' && $layout !== 'referenceTree') {
                continue;
            }
            $data = $block->getData() ?: [];
            $layoutData = $block->getLayoutData() ?? [];

            // Migrate template.
            $template = $data['template'] ?? '';
            $layoutData = $block->getLayoutData() ?? [];
            $existingTemplateName = $layoutData['template_name'] ?? null;
            $templateName = pathinfo($template, PATHINFO_FILENAME);
            $templateCheck = $layout === 'referenceTree' ? 'reference-tree' : 'reference';
            if ($templateName
                && $templateName !== $templateCheck
                && (!$existingTemplateName || $existingTemplateName === $templateCheck)
            ) {
                $layoutData['template_name'] = $templateName;
                $pagesUpdated[$siteSlug][$pageSlug] = $pageSlug;
            }
            unset($data['template']);

            // Make config of block reference flat. Trigger on any reference
            // block that does not yet have the new top-level "fields" key, so
            // blocks in a partial / halfway legacy state are migrated too, not
            // only those still carrying an "args" sub-array.
            if ($layout === 'reference' && !isset($data['fields'])) {
                $args = $data['args'] ?? [];
                $opts = $data['options'] ?? [];
                $heading = $opts['heading'] ?? $data['heading'] ?? '';
                $order = empty($args['order']) ? ['alphabetic' => 'ASC'] : $args['order'];
                $sortBy = key($order) === 'alphabetic' ? 'alphabetic' : 'total';
                $sortOrder = reset($order);
                $data = [
                    'fields' => $args['fields'] ?? [],
                    'type' => $args['type'] ?? 'properties',
                    'resource_name' => $args['resource_name'] ?? 'items',
                    'query' => $args['query'] ?? [],
                    'languages' => $args['languages'] ?? [],
                    'sort_by' => $sortBy,
                    'sort_order' => $sortOrder,
                    'by_initial' => !empty($opts['by_initial']),
                    'link_to_single' => !empty($opts['link_to_single']),
                    'custom_url' => !empty($opts['custom_url']),
                    'skiplinks' => !empty($opts['skiplinks']),
                    'headings' => !empty($opts['headings']),
                    'total' => !empty($opts['total']),
                    'list_by_max' => empty($opts['list_by_max']) ? 0 : (int) $opts['list_by_max'],
                    'subject_property' => $opts['subject_property'] ?? null,
                ];
            } else {
                $heading = $data['options']['heading'] ?? $data['heading'] ?? '';
            }

            // Replace setting "heading".
            if (strlen($heading)) {
                $b = new \Omeka\Entity\SitePageBlock();
                $b->setPage($page);
                $b->setPosition(++$position);
                if ($hasBlockPlus) {
                    $b->setLayout('heading');
                    $b->setData([
                        'text' => $heading,
                        'level' => 2,
                    ]);
                } else {
                    $b->setLayout('html');
                    $b->setData([
                        'html' => '<h2>' . $escape($heading) . '</h2>',
                    ]);
                }
                $entityManager->persist($b);
                $block->setPosition(++$position);
                $pagesUpdated2[$siteSlug][$pageSlug] = $pageSlug;
            }
            unset($data['heading']);

            $block->setData($data);
            $block->setLayoutData($layoutData);
        }
    }

    $entityManager->flush();

    if ($pagesUpdated) {
        $result = array_map('array_values', $pagesUpdated);
        $message = new PsrMessage(
            'The setting "template" was moved to the new block layout settings available since Omeka S v4.1. You may check pages for styles: {json}', // @translate
            ['json' => json_encode($result, 448)]
        );
        $messenger->addWarning($message);
        $logger->warn($message->getMessage(), $message->getContext());
    }

    if ($pagesUpdated2) {
        $result = array_map('array_values', $pagesUpdated2);
        $message = new PsrMessage(
            'The option "heading" was removed from block Reference. New block "Heading" (if module Block Plus is present) or "Html" was prepended to all blocks that had a filled heading. You may check pages for styles: {json}', // @translate
            ['json' => json_encode($result, 448)]
        );
        $messenger->addWarning($message);
        $logger->warn($message->getMessage(), $message->getContext());
    }
}

if (version_compare($oldVersion, '3.4.51', '<')) {
    $message = new PsrMessage(
        'A template has been added to display references as list/grid (mansory).' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.55', '<')) {
    $sql = <<<'SQL'
        SET foreign_key_checks = 0;
        DROP TABLE IF EXISTS reference_metadata;
        SET foreign_key_checks = 1;
        SQL;
    foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $sql) {
        $connection->executeStatement($sql);
    }

    $message = new PsrMessage(
        'The references with single or fallback locales was removed for now due to complex maintainability. The listing of existing references may be different when values have multiple languages. The feature could be reimplemented in a future version.' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare($oldVersion, '3.4.58', '<')) {
    $message = new PsrMessage(
        'A new {link}admin page{link_end} is available to browse all references (properties and classes) with their counts and values.', // @translate
        [
            'link' => sprintf('<a href="%s">', htmlspecialchars($url('admin') . '/reference')),
            'link_end' => '</a>',
        ]
    );
    $message->setEscapeHtml(false);
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.61', '<')) {
    // Some "reference" blocks may still hold the legacy structure
    // {"args": {...}, "options": {...}} when the 3.4.50 migration did not
    // process them (block created after upgrade with a stale form, partial
    // migration, etc.). Re-scan all reference blocks and flatten any
    // remaining legacy structure.
    $blocksRepository = $entityManager->getRepository(\Omeka\Entity\SitePageBlock::class);
    $migrated = 0;
    foreach ($blocksRepository->findBy(['layout' => 'reference']) as $block) {
        $data = $block->getData() ?: [];
        if (isset($data['fields']) || (!isset($data['args']) && !isset($data['options']))) {
            continue;
        }
        $args = $data['args'] ?? [];
        $opts = $data['options'] ?? [];
        $order = empty($args['order']) ? ['alphabetic' => 'ASC'] : $args['order'];
        $newData = [
            'fields' => $args['fields'] ?? [],
            'type' => $args['type'] ?? 'properties',
            'resource_name' => $args['resource_name'] ?? 'items',
            'query' => $args['query'] ?? [],
            'languages' => $args['languages'] ?? [],
            'sort_by' => key($order) === 'alphabetic' ? 'alphabetic' : 'total',
            'sort_order' => reset($order),
            'by_initial' => !empty($opts['by_initial']),
            'link_to_single' => !empty($opts['link_to_single']),
            'custom_url' => !empty($opts['custom_url']),
            'skiplinks' => !empty($opts['skiplinks']),
            'headings' => !empty($opts['headings']),
            'total' => !empty($opts['total']),
            'list_by_max' => empty($opts['list_by_max']) ? 0 : (int) $opts['list_by_max'],
            'subject_property' => $opts['subject_property'] ?? null,
        ];
        $block->setData($newData);
        ++$migrated;
    }
    if ($migrated) {
        $entityManager->flush();
        $messenger->addSuccess(new PsrMessage(
            'Flattened {count} reference block(s) still using the legacy "args"/"options" structure.', // @translate
            ['count' => $migrated]
        ));
    }
}

if (version_compare($oldVersion, '3.4.67', '<')) {
    // The deprecated pages /s/{site}/reference were enabled by default on all
    // sites, so the default config is removed, except on the sites whose page
    // is linked in a navigation, a menu (module Menu) or a page of any site,
    // with a relative or an absolute url.
    $default = ['dcterms-subject' => ['term' => 'dcterms:subject', 'label' => 'Subject']];
    $sitesDefault = [];
    foreach ($connection->executeQuery("SELECT `site`.`id`, `site`.`slug`, `site_setting`.`value` FROM `site_setting` JOIN `site` ON `site`.`id` = `site_setting`.`site_id` WHERE `site_setting`.`id` = 'reference_slugs'")->fetchAllAssociative() as $row) {
        if (json_decode((string) $row['value'], true) === $default) {
            $sitesDefault[(int) $row['id']] = $row['slug'];
        }
    }
    if ($sitesDefault) {
        // Texts that may contain links, by site.
        $texts = [];
        foreach ($connection->executeQuery('SELECT `id`, `navigation` FROM `site`')->fetchAllKeyValue() as $siteId => $navigation) {
            $texts[] = [(int) $siteId, (string) $navigation];
        }
        foreach ($connection->executeQuery("SELECT `site_id`, `value` FROM `site_setting` WHERE `id` LIKE 'menu\\_menu:%'")->fetchAllNumeric() as [$siteId, $value]) {
            $texts[] = [(int) $siteId, (string) $value];
        }
        foreach ($connection->executeQuery('SELECT `site_page`.`site_id`, `site_page_block`.`data` FROM `site_page_block` JOIN `site_page` ON `site_page`.`id` = `site_page_block`.`page_id`')->fetchAllNumeric() as [$siteId, $data]) {
            $texts[] = [(int) $siteId, (string) $data];
        }

        // An absolute or root url contains the slug of the site; a relative
        // url or a root one without slug (module CleanUrl) targets the site of
        // the text.
        $linkedSites = [];
        $collect = function ($value, int $siteId, bool $isUrl = false) use (&$collect, &$linkedSites): void {
            if (is_array($value)) {
                foreach ($value as $key => $subValue) {
                    $collect($subValue, $siteId, $key === 'url');
                }
                return;
            }
            if (!is_string($value) || stripos($value, 'reference') === false) {
                return;
            }
            if (preg_match_all('~/s/([^/"\'\s<>?#]+)/reference(?:/dcterms-subject)?/?(?=["\'\s<>?#]|$)~i', $value, $matches)) {
                foreach ($matches[1] as $slug) {
                    $linkedSites[$slug] = true;
                }
            }
            $urls = $isUrl ? [$value] : [];
            if (preg_match_all('~\bhref\s*=\s*["\']([^"\']+)["\']~i', $value, $matches)) {
                $urls = array_merge($urls, $matches[1]);
            }
            foreach ($urls as $url) {
                $path = (string) parse_url(trim($url), PHP_URL_PATH);
                if (preg_match('~^(?:/|(?:\.\./)*)reference(?:/dcterms-subject)?/?$~i', $path)) {
                    $linkedSites[$siteId] = true;
                }
            }
        };
        foreach ($texts as [$siteId, $text]) {
            $collect(json_decode($text, true) ?? $text, $siteId);
        }

        $removed = [];
        $kept = [];
        foreach ($sitesDefault as $siteId => $slug) {
            if (isset($linkedSites[$siteId]) || isset($linkedSites[$slug])) {
                $kept[] = $slug;
            } else {
                $connection->executeStatement("DELETE FROM `site_setting` WHERE `id` = 'reference_slugs' AND `site_id` = ?", [$siteId]);
                $removed[] = $slug;
            }
        }
        if ($removed) {
            $message = new PsrMessage(
                'The deprecated page of the subjects (/s/slug/reference) was enabled by default. It is removed from these sites, where it is not linked: {sites}. Use a page with a block Reference instead.', // @translate
                ['sites' => implode(', ', $removed)]
            );
            $messenger->addWarning($message);
        }
        if ($kept) {
            $message = new PsrMessage(
                'The deprecated page of the subjects (/s/slug/reference) is kept in these sites, where it is linked: {sites}. Replace it by a page with a block Reference.', // @translate
                ['sites' => implode(', ', $kept)]
            );
            $messenger->addWarning($message);
        }
    }

    // The block may be replayed, so the table is created only when missing.
    $connection->executeStatement(<<<'SQL'
        CREATE TABLE IF NOT EXISTS `reference_cache` (
            `id` VARCHAR(32) NOT NULL,
            `group_key` VARCHAR(32) NOT NULL,
            `created` DATETIME NOT NULL,
            `job_id` INT DEFAULT NULL,
            `args` LONGTEXT NOT NULL COMMENT '(DC2Type:json)',
            `data` LONGTEXT NOT NULL COMMENT '(DC2Type:json)',
            INDEX `idx_group` (`group_key`),
            INDEX `idx_created` (`created`),
            PRIMARY KEY(`id`)
        ) DEFAULT CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci` ENGINE = `InnoDB`
        SQL);

    $message = new PsrMessage(
        'The count of the references of a property (pages of browse and index) is now the number of distinct values, no more the number of values: the totals may be lower, without loss of data. The properties with only uris or linked resources do not display 0 anymore. For a class, a template or an item set, it is the number of distinct titles. The total of each reference counts each resource once, like a search engine. The number of resources is available with the method countResources().' // @translate
    );
    $messenger->addWarning($message);

    // Prepare the cache of the existing blocks. The job runs in another
    // process, so the new version is registered first, else the module is not
    // loaded by the job. This block should remain the last one.
    $isActive = (bool) $connection->executeQuery('SELECT `is_active` FROM `module` WHERE `id` = ?', ['Reference'])->fetchOne();
    if ($isActive) {
        $connection->executeStatement('UPDATE `module` SET `version` = ? WHERE `id` = ?', [$newVersion, 'Reference']);
        require_once dirname(__DIR__, 2) . '/src/Job/WarmCache.php';
        $services->get(\Omeka\Job\Dispatcher::class)->dispatch(\Reference\Job\WarmCache::class);
        $message = new PsrMessage(
            'The references of the blocks that are slow to compute are prepared in background. The lifetime of the cache can be set in the config of the module.' // @translate
        );
        $messenger->addSuccess($message);
    }
}
