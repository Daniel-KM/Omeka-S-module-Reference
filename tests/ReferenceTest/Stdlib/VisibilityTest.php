<?php declare(strict_types=1);

namespace ReferenceTest\Stdlib;

use CommonTest\AbstractHttpControllerTestCase;
use ReferenceTest\ReferenceTestTrait;

/**
 * Tests the visibility of the references of properties for each identity.
 */
class VisibilityTest extends AbstractHttpControllerTestCase
{
    use ReferenceTestTrait;

    protected $author;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
        $this->author = $this->api()->create('users', [
            'o:email' => 'zz-reference-author@example.org',
            'o:name' => 'Author',
            'o:role' => 'author',
            'o:is_active' => true,
        ])->getContent();

        $adminId = $this->getServiceLocator()->get('Omeka\AuthenticationService')->getIdentity()->getId();
        $this->createOwnedItem($adminId, true, 'ZzVis Public', true);
        $this->createOwnedItem($adminId, false, 'ZzVis Admin private', true);
        $this->createOwnedItem($this->author->id(), true, 'ZzVis Author private value', false);
        $this->createOwnedItem($this->author->id(), false, 'ZzVis Author private', true);
    }

    public function tearDown(): void
    {
        $this->loginAdmin();
        $this->cleanupResources();
        if ($this->author) {
            $this->getEntityManager()->clear();
            $this->api()->delete('users', $this->author->id());
        }
        parent::tearDown();
    }

    public function testVisibilityByIdentity(): void
    {
        $auth = $this->getServiceLocator()->get('Omeka\AuthenticationService');

        $this->assertSame([
            'ZzVis Admin private',
            'ZzVis Author private',
            'ZzVis Author private value',
            'ZzVis Public',
        ], $this->listValues());

        $auth->getStorage()->write($this->getEntityManager()->find(\Omeka\Entity\User::class, $this->author->id()));
        $this->assertSame([
            'ZzVis Author private',
            'ZzVis Author private value',
            'ZzVis Public',
        ], $this->listValues());

        $auth->clearIdentity();
        $this->assertSame(['ZzVis Public'], $this->listValues());
    }

    /**
     * Get the references with a new service, that stores the current user.
     */
    protected function listValues(): array
    {
        $references = $this->getServiceLocator()->build('Reference\References');
        $options = ['filters' => ['begin' => ['ZzVis']]];
        $result = $references(['fields' => ['dcterms:subject']], [], $options)->list();
        $values = array_column($result['fields']['o:references'], 'val');
        $this->assertSame(count($values), $references(['fields' => ['dcterms:subject']], [], $options)->count()['fields']);
        return $values;
    }

    protected function createOwnedItem(int $ownerId, bool $isPublic, string $subject, bool $isPublicValue): void
    {
        $item = $this->api()->create('items', [
            'o:is_public' => $isPublic,
            'o:owner' => ['o:id' => $ownerId],
            'dcterms:subject' => [[
                'type' => 'literal',
                'property_id' => $this->getServiceLocator()->get('Common\EasyMeta')->propertyId('dcterms:subject'),
                '@value' => $subject,
                'is_public' => $isPublicValue,
            ]],
        ])->getContent();
        $this->createdResources[] = ['type' => 'items', 'id' => $item->id()];
    }
}
