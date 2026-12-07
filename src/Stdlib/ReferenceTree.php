<?php declare(strict_types=1);

namespace Reference\Stdlib;

class ReferenceTree
{
    /**
     * @var \Reference\Stdlib\References
     */
    protected $references;

    public function __construct(
        References $references
    ) {
        $this->references = $references;
    }

    /**
     * Convert a tree from string format to an array of texts with level.
     *
     * Example of a dash tree:
     *
     * Europe
     * - France
     * -- Paris
     * - United Kingdom
     * -- England
     * --- London
     * -- Scotland
     * Asia
     * - Japan
     *
     * Converted into:
     *
     * [
     *     0 => [Europe => 0],
     *     1 => [France => 1]
     *     2 => [Paris => 2]
     *     3 => United Kingdom => 1]
     *     4 => [England => 2]
     *     5 => [London => 3]
     *     6 => [Scotland => 2]
     *     7 => [Asia => 0]
     *     8 => [Japan => 1]
     * ]
     *
     * @param string $dashTree A tree with levels represented with dashes.
     * @return array Array with an associative array as value, containing text
     * as key and level as value (0 based).
     */
    public function convertTreeToLevels(string $dashTree): array
    {
        // The strtr() allows to fix Apple copy/paste.
        $values = array_filter(array_map('trim', explode("\n", strtr($dashTree, ["\r\n" => "\n", "\n\r" => "\n", "\r" => "\n"]))));
        return array_reduce($values, function ($result, $item) {
            $first = substr($item, 0, 1);
            $space = strpos($item, ' ');
            $level = ($first !== '-' || $space === false) ? 0 : $space;
            $value = trim($level == 0 ? $item : substr($item, $space));
            $result[] = [$value => $level];
            return $result;
        }, []);
    }

    /**
     * Convert a tree from array format to string format.
     *
     * @param array $levels Array of arrays with text as key and level as value.
     * @return string
     */
    public function convertLevelsToTree(array $levels): string
    {
        $tree = array_map(function ($v) {
            $level = reset($v);
            $term = trim((string) key($v));
            return $level ? str_repeat('-', $level) . ' ' . $term : $term;
        }, $levels);
        return implode("\n", $tree);
    }

    /**
     * Convert a tree from flat array format to string format
     *
     * @param array $levels A flat array with text as key and level as value.
     * @return string
     */
    public function convertFlatLevelsToTree(array $levels): string
    {
        $tree = array_map(fn ($v, $k) => $v ? str_repeat('-', $v) . ' ' . trim($k) : trim($k), $levels, array_keys($levels));
        return implode("\n", $tree);
    }

    /**
     * Get a prepared tree of values.
     *
     * @uses http://www.jqueryscript.net/other/jQuery-Flat-Folder-Tree-Plugin-simplefolders.html
     *
     * Note: Sql searches are case insensitive, so the all the values must be
     * case-insisitively unique.
     *
     * @param array|string $referenceLevels References and levels to show as
     * array or dash tree.
     * @param array $query An Omeka search query to limit results.
     * @param array $options Options to display the references.
     * - term (string): Term or id to search (dcterms:subject by default).
     * - type (string): "properties" (default), "resource_classes", "item_sets"
     *   "resource_templates".
     * - resource_name: items (default), "item_sets", "media", "resources".
     * - branch: Managed terms are branches (path separated with " :: ")
     * - first (bool): Get the first value.
     * @return array.
     */
    public function getTree($referenceLevels, ?array $query = null, ?array $options = null): array
    {
        if (!is_array($referenceLevels)) {
            $referenceLevels = $this->convertTreeToLevels($referenceLevels);
        }

        if (empty($referenceLevels)) {
            return [];
        }

        $default = [
            'fields' => [
                'dcterms:subject',
            ],
            'type' => 'properties',
            'resource_name' => 'items',
            'branch' => false,
            'first' => false,
            'link_to_single' => false,
        ];
        $options = $options ? $options + $default : $default;
        $options['initial'] = false;

        // Sql searches are case insensitive, so a convert should be done.
        $isBranch = $options['branch'];
        if ($isBranch) {
            $branches = [];
            $lowerBranches = [];
            $levels = [];
            foreach ($referenceLevels as $referenceLevel) {
                $level = reset($referenceLevel);
                $reference = key($referenceLevel);
                $levels[$level] = $reference;
                $branch = '';
                for ($i = 0; $i < $level; ++$i) {
                    $branch .= $levels[$i] . ' :: ';
                }
                $branch .= $reference;
                $branches[] = $branch;
                $lowerBranches[] = mb_strtolower($branch);
            }
            $options['filters']['values'] = $lowerBranches;
        }
        // Simple tree.
        else {
            $lowerReferences = array_map(fn ($v) => mb_strtolower((string) key($v)), $referenceLevels);
            $options['filters']['values'] = $lowerReferences;
        }
        $totals = $this->references
            ->__invoke(['tree' => $options['fields']], $query, $this->referencesOptions($options))
            ->list();
        $totals = isset($totals['tree']) ? $totals['tree']['o:references'] : [];

        $lowerValues = [];
        foreach ($totals as $value) {
            $key = mb_strtolower((string) $value['val']);
            unset($value['val']);
            $lowerValues[$key] = $value;
        }

        // Merge of the two references arrays.
        $result = [];
        $lowers = $isBranch ? $lowerBranches : $lowerReferences;
        foreach ($referenceLevels as $key => $referenceLevel) {
            $level = reset($referenceLevel);
            $reference = key($referenceLevel);
            $lower = $lowers[$key];
            if (isset($lowerValues[$lower])) {
                $referenceData = [
                    'total' => $lowerValues[$lower]['total'],
                    'first' => $options['link_to_single'] ? $lowerValues[$lower]['first'] : null,
                ];
            } else {
                $referenceData = [
                    'total' => 0,
                    'first' => null,
                ];
            }
            $referenceData['val'] = $reference;
            $referenceData['level'] = $level;
            if ($isBranch) {
                $referenceData['branch'] = $branches[$key];
            }
            $result[] = $referenceData;
        }

        return $result;
    }

    /**
     * Get the options of the references, without the options of display.
     *
     * The block and the job that prepares the cache use the same options, so
     * the same results.
     */
    protected function referencesOptions(array $options): array
    {
        $options['first'] = !empty($options['first'])
            || !empty($options['link_to_single'])
            || !empty($options['custom_url'])
            || !empty($options['thumbnail']);
        unset(
            $options['fields'],
            $options['branch'],
            $options['raw'],
            $options['search_config'],
            $options['thumbnail'],
            $options['link_to_single'],
            $options['custom_url'],
            $options['expanded'],
            $options['template'],
            $options['query_type']
        );
        // The order of the keys is part of the key of the cache.
        ksort($options);
        return $options;
    }
}
