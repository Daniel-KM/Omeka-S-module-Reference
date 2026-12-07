<?php declare(strict_types=1);

namespace ReferenceTest\Stdlib;

use CommonTest\AbstractHttpControllerTestCase;
use Reference\Stdlib\References;
use ReferenceTest\ReferenceTestTrait;

/**
 * The initial of a value skips the leading signs, like "ʿ" or "«".
 *
 * @group stdlib
 */
class SkippedLeadingCharactersTest extends AbstractHttpControllerTestCase
{
    use ReferenceTestTrait;

    /**
     * @var \Reference\Stdlib\References
     */
    protected $references;

    protected array $itemIds = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
        $this->references = $this->getServiceLocator()->get('Reference\References');
        foreach (['ʿAyn-Manâwir', 'Abydos', '« Babylone »', 'Thèbes', '1848'] as $subject) {
            $this->itemIds[] = $this->createItem([
                'dcterms:title' => [['@value' => "Item $subject"]],
                'dcterms:subject' => [['@value' => $subject]],
            ])->id();
        }
    }

    public function tearDown(): void
    {
        $this->cleanupResources();
        parent::tearDown();
    }

    public function testSkipLeadingCharacters(): void
    {
        $this->assertSame('Ayn-Manâwir', References::skipLeadingCharacters('ʿAyn-Manâwir'));
        $this->assertSame('Babylone »', References::skipLeadingCharacters("«\u{00A0}Babylone »"));
        $this->assertSame('Abydos', References::skipLeadingCharacters('Abydos'));
    }

    public function testInitialsSkipLeadingCharacters(): void
    {
        $result = $this->references->__invoke(['dcterms:subject'], ['id' => $this->itemIds])->initials();
        $initials = $result['dcterms:subject']['o:references'];
        $this->assertSame(2, (int) ($initials['A'] ?? 0));
        $this->assertArrayHasKey('B', $initials);
        $this->assertArrayNotHasKey('ʿ', $initials);
        $this->assertArrayNotHasKey('«', $initials);
    }

    public function testFilterBeginSkipsLeadingCharacters(): void
    {
        $result = $this->references
            ->__invoke(['dcterms:subject'], ['id' => $this->itemIds], ['filters' => ['begin' => ['A']]])
            ->list();
        $values = array_column($result['dcterms:subject']['o:references'], 'val');
        sort($values);
        $this->assertSame(['Abydos', 'ʿAyn-Manâwir'], $values);
    }
}
