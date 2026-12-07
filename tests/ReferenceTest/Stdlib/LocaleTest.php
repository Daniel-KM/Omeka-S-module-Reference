<?php declare(strict_types=1);

namespace ReferenceTest\Stdlib;

use CommonTest\AbstractHttpControllerTestCase;
use ReferenceTest\ReferenceTestTrait;

/**
 * Tests the references by locale and the fields of the listed resources.
 */
class LocaleTest extends AbstractHttpControllerTestCase
{
    use ReferenceTestTrait;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
    }

    public function tearDown(): void
    {
        $this->cleanupResources();
        parent::tearDown();
    }

    /**
     * Linked resources are listed with their title in the requested locale.
     */
    public function testLinkedResourcesUseLocalizedTitle(): void
    {
        $bilingual = $this->createFromValues(['dcterms:title' => [['ZzLoc livre', 'fra'], ['ZzLoc book', 'eng']]]);
        $noLang = $this->createFromValues(['dcterms:title' => [['ZzLoc Otlet', null]]]);
        foreach ([$bilingual, $noLang] as $target) {
            $this->createFromValues(['dcterms:relation' => [$target]]);
        }

        $cases = [
            [['fra'], ['ZzLoc livre']],
            [['eng'], ['ZzLoc book']],
            [['null'], ['ZzLoc Otlet']],
            [['fra', 'null'], ['ZzLoc livre', 'ZzLoc Otlet']],
        ];
        foreach ($cases as [$locale, $expected]) {
            $options = ['locale' => $locale, 'filters' => ['begin' => ['ZzLoc']]];
            $this->assertEqualsCanonicalizing($expected, array_column($this->references('dcterms:relation', $options), 'val'));
            $references = $this->getServiceLocator()->get('Reference\References');
            $this->assertSame(count($expected), $references(['fields' => ['dcterms:relation']], [], $options)->count()['fields']);
        }
    }

    /**
     * The locale "null" returns the literal values without language.
     */
    public function testLiteralValuesWithoutLanguage(): void
    {
        $this->createFromValues(['dcterms:subject' => [['ZzLit sans', null], ['ZzLit avec', 'fra']]]);

        $filters = ['begin' => ['ZzLit']];
        $this->assertSame(['ZzLit sans'], array_column($this->references('dcterms:subject', ['locale' => ['null'], 'filters' => $filters]), 'val'));
        $this->assertSame(['ZzLit avec'], array_column($this->references('dcterms:subject', ['locale' => ['fra'], 'filters' => $filters]), 'val'));
    }

    /**
     * A resource without title is listed, and its item sets are output.
     */
    public function testListedResourcesWithoutTitleAndItemSets(): void
    {
        $itemSet = $this->createItemSet(['dcterms:title' => [['@value' => 'ZzSet']]]);
        $item = $this->createFromValues(['dcterms:subject' => [['ZzList', 'fra']]], ['o:item_set' => [['o:id' => $itemSet->id()]]]);

        $references = $this->references('dcterms:subject', [
            'locale' => ['fra', 'null'],
            'list_by_max' => 10,
            'fields' => ['o:id', 'o:item_set'],
            'filters' => ['begin' => ['ZzList']],
        ]);
        $this->assertSame(
            [['o:id' => $item->id(), 'o:item_set' => [['o:id' => $itemSet->id()]]]],
            array_values($references[0]['resources'])
        );
    }

    protected function references(string $term, array $options): array
    {
        $references = $this->getServiceLocator()->get('Reference\References');
        return array_values($references(['fields' => [$term]], [], $options)->list()['fields']['o:references']);
    }

    /**
     * @param array $values By term, list of [value, lang] or linked items.
     */
    protected function createFromValues(array $values, array $data = [])
    {
        $easyMeta = $this->getServiceLocator()->get('Common\EasyMeta');
        foreach ($values as $term => $list) {
            foreach ($list as $value) {
                $data[$term][] = ['property_id' => $easyMeta->propertyId($term)] + (is_array($value)
                    ? ['type' => 'literal', '@value' => $value[0], '@language' => $value[1]]
                    : ['type' => 'resource:item', 'value_resource_id' => $value->id()]);
            }
        }
        $item = $this->api()->create('items', $data)->getContent();
        $this->createdResources[] = ['type' => 'items', 'id' => $item->id()];
        return $item;
    }
}
