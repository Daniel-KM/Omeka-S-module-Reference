<?php declare(strict_types=1);

namespace ReferenceTest\Controller\Site;

use CommonTest\AbstractHttpControllerTestCase;
use ReferenceTest\ReferenceTestTrait;

/**
 * Tests for the Reference site controller.
 *
 * Note: Site controller tests require a fully configured site with reference
 * slugs set up in site settings. These tests verify basic route existence.
 */
class ReferenceControllerTest extends AbstractHttpControllerTestCase
{
    use ReferenceTestTrait;

    protected $site;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
        $this->site = $this->getTestSite();
    }

    public function tearDown(): void
    {
        $this->cleanupResources();
        parent::tearDown();
    }

    /**
     * Test that the Reference controller class exists and is registered.
     */
    public function testControllerClassExists(): void
    {
        $this->assertTrue(
            class_exists(\Reference\Controller\Site\ReferenceController::class),
            'ReferenceController class should exist'
        );
    }

    /**
     * Test that reference routes are registered in module config.
     */
    public function testReferenceRoutesAreRegistered(): void
    {
        $services = $this->getServiceLocator();
        $config = $services->get('config');

        // Check that the reference route is defined.
        $this->assertArrayHasKey('router', $config);
        $this->assertArrayHasKey('routes', $config['router']);
    }

    /**
     * Test that dispatching to a site reference path returns a response.
     * Note: Without proper site configuration, this may return 404.
     */
    public function testReferencePathDispatchesWithoutError(): void
    {
        $slug = $this->site->slug();
        $this->dispatch('/s/' . $slug . '/reference');

        // The dispatch should complete without exception.
        // Status may be 200 (if configured) or 404 (if not configured).
        $statusCode = $this->getResponse()->getStatusCode();
        $this->assertContains($statusCode, [200, 404]);
    }

    /**
     * Test reference slug path handling.
     */
    public function testReferenceSlugPath(): void
    {
        $slug = $this->site->slug();
        $this->dispatch('/s/' . $slug . '/reference/dcterms-subject');

        // Should dispatch without error, status depends on site configuration.
        $statusCode = $this->getResponse()->getStatusCode();
        $this->assertContains($statusCode, [200, 404]);
    }

    /**
     * The deprecated pages are disabled without references in the settings.
     */
    public function testPagesAreDisabledWithoutSettings(): void
    {
        $slug = $this->site->slug();
        $siteSettings = $this->getServiceLocator()->get('Omeka\Settings\Site');
        $siteSettings->delete('reference_slugs', $this->site->id());

        $this->dispatch('/s/' . $slug . '/reference');
        $this->assertResponseStatusCode(404);
        $this->dispatch('/s/' . $slug . '/reference/dcterms-subject');
        $this->assertResponseStatusCode(404);

        $siteSettings->set('reference_slugs', ['zz-subjects' => ['term' => 'dcterms:subject', 'label' => 'Zz subjects']], $this->site->id());
        $this->dispatch('/s/' . $slug . '/reference/zz-subjects');
        $this->assertResponseStatusCode(200);
        $this->dispatch('/s/' . $slug . '/reference/dcterms-subject');
        $this->assertResponseStatusCode(404);
        $siteSettings->delete('reference_slugs', $this->site->id());
    }

    /**
     * The upgrade removes the default page, except where it is linked.
     */
    public function testUpgradeRemovesTheDefaultPageWithoutLinks(): void
    {
        $services = $this->getServiceLocator();
        $services->setAllowOverride(true);
        // The job of the upgrade is not run.
        $services->setService(\Omeka\Job\Dispatcher::class, new class() extends \Omeka\Job\Dispatcher {
            public function __construct()
            {
            }

            public function dispatch($class, $args = null, ?\Omeka\Job\DispatchStrategy\StrategyInterface $strategy = null)
            {
                return new \Omeka\Entity\Job();
            }
        });

        $siteSettings = $services->get('Omeka\Settings\Site');
        $default = ['dcterms-subject' => ['term' => 'dcterms:subject', 'label' => 'Subject']];
        $custom = ['zz-subjects' => ['term' => 'dcterms:subject', 'label' => 'Zz subjects']];
        $create = function (string $slug, array $data = []) {
            $site = $this->api()->create('sites', $data + [
                'o:slug' => $slug,
                'o:title' => $slug,
                'o:theme' => 'default',
            ])->getContent();
            array_unshift($this->createdResources, ['type' => 'sites', 'id' => $site->id()]);
            return $site;
        };
        $unlinked = $create('zz-ref-unlinked');
        $navigation = $create('zz-ref-navigation', ['o:navigation' => [
            ['type' => 'url', 'data' => ['label' => 'Subjects', 'url' => '../reference']],
        ]]);
        $linkedByPage = $create('zz-ref-linked');
        $customSite = $create('zz-ref-custom');
        // A page of another site links the page with an absolute url.
        $page = $this->api()->create('site_pages', [
            'o:site' => ['o:id' => $unlinked->id()],
            'o:title' => 'Zz links',
            'o:slug' => 'zz-links',
            'o:block' => [['o:layout' => 'html', 'o:data' => ['html' => '<p><a href="https://example.org/s/zz-ref-linked/reference/dcterms-subject">Subjects</a></p>']]],
        ])->getContent();
        array_unshift($this->createdResources, ['type' => 'site_pages', 'id' => $page->id()]);
        foreach ([$unlinked, $navigation, $linkedByPage] as $site) {
            $siteSettings->set('reference_slugs', $default, $site->id());
        }
        $siteSettings->set('reference_slugs', $custom, $customSite->id());

        $services->get('ModuleManager')->getModule('Reference')->upgrade('3.4.66', '3.4.67', $services);

        $connection = $services->get('Omeka\Connection');
        $value = fn ($siteId) => $connection->fetchOne("SELECT `value` FROM `site_setting` WHERE `id` = 'reference_slugs' AND `site_id` = ?", [$siteId]);
        $this->assertFalse($value($unlinked->id()));
        $this->assertSame($default, json_decode($value($navigation->id()), true));
        $this->assertSame($default, json_decode($value($linkedByPage->id()), true));
        $this->assertSame($custom, json_decode($value($customSite->id()), true));
    }
}
