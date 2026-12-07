<?php declare(strict_types=1);

namespace ReferenceTest\Stdlib;

use CommonTest\AbstractHttpControllerTestCase;
use ReferenceTest\ReferenceTestTrait;

/**
 * Tests the count, the display of an empty list and the sort of references.
 */
class CountAndSortTest extends AbstractHttpControllerTestCase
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
     * The count is the one of the distinct references, linked resources and
     * uris included, not the one of the literal values.
     */
    public function testCountIsTheNumberOfReferences(): void
    {
        $target = $this->createItem(['dcterms:title' => [['@value' => 'ZzCount target']]]);
        $this->createItem(['dcterms:subject' => [['@value' => 'ZzCount Alpha'], ['@value' => 'ZzCount Beta']]]);
        $this->createItem(['dcterms:subject' => [['@value' => 'ZzCount Alpha']]]);
        $relationId = $this->getServiceLocator()->get('Common\EasyMeta')->propertyId('dcterms:relation');
        foreach ([1, 2] as $i) {
            $item = $this->api()->create('items', [
                'dcterms:relation' => [['type' => 'resource:item', 'property_id' => $relationId, 'value_resource_id' => $target->id()]],
            ])->getContent();
            $this->createdResources[] = ['type' => 'items', 'id' => $item->id()];
        }

        $references = $this->getServiceLocator()->get('Reference\References');
        $cases = [
            ['dcterms:subject', ['filters' => ['begin' => ['ZzCount']]], 2],
            ['dcterms:relation', ['filters' => ['begin' => ['ZzCount']]], 1],
        ];
        foreach ($cases as [$term, $options, $expected]) {
            $fields = ['fields' => [$term]];
            $this->assertSame($expected, $references($fields, [], $options)->count()['fields'], $term);
            $this->assertCount($expected, $references($fields, [], $options)->list()['fields']['o:references'], $term);
        }
    }

    /**
     * The references of a class are the distinct titles of its resources.
     */
    public function testCountForResourceClass(): void
    {
        $classId = $this->getServiceLocator()->get('Common\EasyMeta')->resourceClassId('dctype:Text');
        foreach (['ZzClass Alpha', 'ZzClass Alpha', 'ZzClass Beta'] as $title) {
            $item = $this->api()->create('items', [
                'o:resource_class' => ['o:id' => $classId],
                'dcterms:title' => [['type' => 'literal', 'property_id' => 1, '@value' => $title]],
            ])->getContent();
            $this->createdResources[] = ['type' => 'items', 'id' => $item->id()];
        }

        $references = $this->getServiceLocator()->get('Reference\References');
        $fields = ['fields' => ['dctype:Text']];
        $options = ['filters' => ['begin' => ['ZzClass']]];
        $this->assertSame(2, $references($fields, [], $options)->count()['fields']);
        $this->assertCount(2, $references($fields, [], $options)->list()['fields']['o:references']);
        $this->assertSame(3, $references($fields, [], $options)->countResources()['fields']);
    }

    public function testCountResourcesForProperty(): void
    {
        $this->createItem(['dcterms:subject' => [['@value' => 'ZzRes Alpha'], ['@value' => 'ZzRes Beta']]]);
        $this->createItem(['dcterms:subject' => [['@value' => 'ZzRes Alpha'], ['@value' => 'ZzRes Alpha']]]);
        $this->createItem(['dcterms:subject' => [['@value' => 'ZzOther']]]);

        $helper = $this->getServiceLocator()->get('ViewHelperManager')->get('references');
        $options = ['filters' => ['begin' => ['ZzRes']]];
        $this->assertSame(2, $helper->count('dcterms:subject', [], $options));
        $this->assertSame(2, $helper->countResources('dcterms:subject', [], $options));
        $this->assertSame(['ZzRes Alpha' => 2], $helper->countResources(['ZzRes Alpha' => 'dcterms:subject'], [], ['filters' => ['begin' => ['ZzRes Alpha']]]));
    }

    /**
     * A resource is counted once, even when a value is duplicated in it or set
     * in multiple listed properties.
     */
    public function testTotalCountsResourcesOnce(): void
    {
        $this->createItem([
            'dcterms:subject' => [['@value' => 'ZzTotal Alpha'], ['@value' => 'ZzTotal Alpha']],
            'dcterms:creator' => [['@value' => 'ZzTotal Alpha']],
        ]);
        $this->createItem(['dcterms:subject' => [['@value' => 'ZzTotal Alpha']]]);

        $result = $this->getServiceLocator()->get('Reference\References')(
            ['fields' => ['dcterms:subject', 'dcterms:creator']],
            [],
            ['filters' => ['begin' => ['ZzTotal']], 'output' => 'associative']
        )->list();
        $this->assertSame(['ZzTotal Alpha' => 2], $result['fields']['o:references']);
    }

    public function testDisplayIsEmptyWithoutReferences(): void
    {
        $helper = $this->getServiceLocator()->get('ViewHelperManager')->get('references');
        $html = $helper->displayListForFields(['fields' => ['dcterms:subject']], [], [
            'filters' => ['begin' => ['ZzNoReference']],
            'skiplinks' => false,
            'headings' => false,
        ]);
        $this->assertSame('', $html);
    }

    /**
     * @dataProvider invalidSortProvider
     */
    public function testInvalidSortIsAlphabetic(array $options): void
    {
        $this->createItem(['dcterms:subject' => [['@value' => 'ZzSort bb'], ['@value' => 'ZzSort a']]]);
        $this->createItem(['dcterms:subject' => [['@value' => 'ZzSort bb']]]);

        $references = $this->getServiceLocator()->get('Reference\References');
        $fields = ['fields' => ['dcterms:subject']];
        $base = ['filters' => ['begin' => ['ZzSort']]];
        $alphabetic = $references($fields, [], $base)->list();
        $this->assertSame(['ZzSort a', 'ZzSort bb'], array_column($alphabetic['fields']['o:references'], 'val'));
        $this->assertSame($alphabetic, $references($fields, [], $base + $options)->list());
    }

    public function invalidSortProvider(): array
    {
        return [
            'sql expression' => [['sort_by' => 'LENGTH(val) DESC, val']],
            'sub-query' => [['sort_by' => '(SELECT 1)']],
            'unknown column' => [['sort_by' => 'nonexistent']],
            'column without its option' => [['sort_by' => 'first']],
        ];
    }

    public function testSortByColumnThenAlphabetic(): void
    {
        $this->createItem(['dcterms:subject' => [['@value' => 'ZzTie a', '@language' => 'fra']]]);
        $this->createItem(['dcterms:subject' => [['@value' => 'ZzTie c', '@language' => 'eng']]]);
        $this->createItem(['dcterms:subject' => [['@value' => 'ZzTie b', '@language' => 'eng']]]);

        $result = $this->getServiceLocator()->get('Reference\References')(
            ['fields' => ['dcterms:subject']],
            [],
            ['filters' => ['begin' => ['ZzTie']], 'lang' => true, 'sort_by' => 'lang']
        )->list();
        $this->assertSame(['ZzTie b', 'ZzTie c', 'ZzTie a'], array_column($result['fields']['o:references'], 'val'));
    }
}
