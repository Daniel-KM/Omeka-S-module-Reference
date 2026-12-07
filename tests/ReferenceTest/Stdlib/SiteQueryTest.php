<?php declare(strict_types=1);

namespace ReferenceTest\Stdlib;

use CommonTest\AbstractHttpControllerTestCase;
use ReferenceTest\ReferenceTestTrait;

/**
 * Tests the references limited to a site, processed without the api.
 */
class SiteQueryTest extends AbstractHttpControllerTestCase
{
    use ReferenceTestTrait;

    protected $site;

    protected $otherSite;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
        $this->site = $this->getTestSite();
        $this->otherSite = $this->api()->create('sites', [
            'o:title' => 'Other site',
            'o:slug' => 'zz-reference-other-site',
            'o:theme' => 'default',
        ])->getContent();
        $this->createdResources[] = ['type' => 'sites', 'id' => $this->otherSite->id()];

        $this->createSiteItem($this->site->id(), 'ZzSite Alpha', true);
        $this->createSiteItem($this->site->id(), 'ZzSite Alpha', false);
        $this->createSiteItem($this->site->id(), 'ZzSite Beta', true);
        $this->createSiteItem($this->otherSite->id(), 'ZzSite Gamma', true);
    }

    public function tearDown(): void
    {
        $this->cleanupResources();
        parent::tearDown();
    }

    public function testSiteQueryIsSameAsApiQuery(): void
    {
        $options = ['filters' => ['begin' => ['ZzSite']], 'first' => true, 'initial' => true];
        $siteQuery = ['site_id' => $this->site->id()];
        // Any other argument requires the api.
        $apiQuery = $siteQuery + ['resource_class_id' => []];

        $references = $this->getServiceLocator()->get('Reference\References');
        $bySite = $references(['fields' => ['dcterms:subject']], $siteQuery, $options)->list();
        $byApi = $references(['fields' => ['dcterms:subject']], $apiQuery, $options)->list();
        $this->assertSame($byApi, $bySite);

        $totals = array_column($bySite['fields']['o:references'], 'total', 'val');
        $this->assertSame(['ZzSite Alpha' => 2, 'ZzSite Beta' => 1], $totals);
    }

    protected function createSiteItem(int $siteId, string $subject, bool $isPublic): void
    {
        $item = $this->api()->create('items', [
            'o:is_public' => $isPublic,
            'o:site' => [$siteId],
            'dcterms:subject' => [[
                'type' => 'literal',
                'property_id' => $this->getServiceLocator()->get('Common\EasyMeta')->propertyId('dcterms:subject'),
                '@value' => $subject,
            ]],
        ])->getContent();
        $this->createdResources[] = ['type' => 'items', 'id' => $item->id()];
    }
}
